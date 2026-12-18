<?php
declare(strict_types=1);

use Customs\FieldMapping\FieldCatalog;
use Customs\FieldMapping\MappingProvider;
use Customs\FieldMapping\ModelMapping;

final class ScriptedMappingProvider implements MappingProvider
{
    /** @var list<array> */
    public array $requests = [];
    /** @param callable(array): array $reply receives the decoded user payload, returns model JSON */
    public function __construct(private $reply) {}
    public function name(): string { return 'scripted'; }
    public function model(): string { return 'scripted-1'; }
    public function complete(string $system, string $user): array
    {
        $payload = json_decode($user, true, 512, JSON_THROW_ON_ERROR);
        $this->requests[] = $payload;
        return ['json' => ($this->reply)($payload), 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5], 'model' => 'scripted-1'];
    }
}

function modelMappingOcr(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
}

test('whole document set goes in one request when it fits the limit', function (): void {
    $provider = new ScriptedMappingProvider(fn(array $payload): array => ['goodsLines' => [], 'documentRecords' => [], 'candidates' => [['graphId' => '22', 'field' => 'declaration.invoiceCurrency', 'value' => 'CNY', 'documentCode' => '04021', 'quote' => 'UNIT PRICE (CNY)']]]);
    $result = (new ModelMapping($provider, 400000))->run(modelMappingOcr(), (new FieldCatalog())->targets());
    same(1, count($provider->requests));
    same(['all'], array_column($result['requests'], 'group'));
    same(1, count($result['candidates']));
    same(['prompt_tokens' => 10, 'completion_tokens' => 5], $result['usage']);
    same(['scripted', 'scripted-1'], [$result['provider'], $result['model']]);
});

test('oversized set is split into declaration, parties and goods requests, each with all documents, and results merge', function (): void {
    $provider = new ScriptedMappingProvider(function (array $payload): array {
        $graph = $payload['fields'][0]['graphId'];
        return [
            'goodsLines' => [['line' => 1, 'description' => 'Travel reducer', 'quote' => 'Travel reducer']],
            'documentRecords' => [['fileName' => '02016-СМР.pdf', 'number' => 'SD20260995']],
            'candidates' => [['graphId' => $graph, 'field' => $payload['fields'][0]['field'], 'value' => 'v' . $graph, 'documentCode' => '04021', 'quote' => 'q']],
        ];
    });
    $mapping = new ModelMapping($provider, 115000);
    $result = $mapping->run(modelMappingOcr(), (new FieldCatalog())->targets());
    same(['declaration', 'parties', 'goods'], array_column($result['requests'], 'group'));
    foreach ($provider->requests as $request) same(10, count($request['documents']));
    same(['documentRecords', 'candidates'], $provider->requests[0]['tasks']);
    same(['goodsLines', 'candidates'], $provider->requests[2]['tasks']);
    same(1, count($result['goodsLines']));
    same(1, count($result['documentRecords']));
    same(3, count($result['candidates']));
    same(30, $result['usage']['prompt_tokens']);
});

test('set that does not fit even per group fails with context_too_large and measured sizes', function (): void {
    $provider = new ScriptedMappingProvider(fn(): array => ['candidates' => []]);
    try {
        (new ModelMapping($provider, 20000))->run(modelMappingOcr(), (new FieldCatalog())->targets());
        throw new RuntimeException('Expected failure');
    } catch (Customs\Http\ApiError $error) {
        same('CONTEXT_TOO_LARGE', $error->errorCode);
        same(20000, $error->details['limitBytes']);
        truth($error->details['measuredBytes']['all'] > 20000 && isset($error->details['measuredBytes']['goods']), 'Measured sizes');
    }
    same([], $provider->requests);
});
