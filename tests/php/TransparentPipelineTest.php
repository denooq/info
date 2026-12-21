<?php
declare(strict_types=1);

use Customs\AI\MistralClient;
use Customs\AI\OcrProvider;
use Customs\AI\Pipeline;
use Customs\Config;
use Customs\Documents\Uploads;
use Customs\FieldMapping\MappingProvider;
use Customs\Http\ApiError;
use Customs\Storage\SessionStore;

/** Replays the recorded Mistral OCR text of corpus SD20260995 per uploaded file. */
final class RecordedOcrProvider implements OcrProvider
{
    public int $calls = 0;
    /** @param array<string, list<string>> $pagesByPath storage path => page texts */
    public function __construct(public array $pagesByPath = []) {}
    public function name(): string { return 'mistral'; }
    public function model(): string { return 'mistral-ocr-4-1'; }
    public function recognizeBatch(array $requests, string $directory, callable $complete): void
    {
        foreach ($requests as $id => $request) {
            $this->calls++;
            $texts = $this->pagesByPath[realpath($request['path'])] ?? [];
            $complete((string) $id, ['model' => 'mistral-ocr-4-1', 'usage_info' => [], 'pages' => array_map(static fn(int $index): array => ['index' => $index, 'markdown' => $texts[$index] ?? ''], $request['pages'])], null);
        }
    }
}

final class RecordedMappingProvider implements MappingProvider
{
    public int $calls = 0;
    public int $tnvedCalls = 0;
    public ?ApiError $failure = null;
    public function name(): string { return 'mistral'; }
    public function model(): string { return 'mistral-large-latest'; }
    public function complete(string $system, string $user): array
    {
        // The TNVED advisor (graph 33) asks after the mapping; it is counted apart from the mapping calls.
        if (str_starts_with($system, 'Версия ' . \Customs\AI\TnvedAdvisor::VERSION)) { $this->tnvedCalls++; return ['json' => ['goods' => []], 'usage' => [], 'model' => 'mistral-large-latest']; }
        $this->calls++;
        if ($this->failure !== null) throw $this->failure;
        $json = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/model-reply-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR)['json'];
        return ['json' => $json, 'usage' => ['prompt_tokens' => 20496, 'completion_tokens' => 19735], 'model' => 'mistral-large-latest'];
    }
}

/** @return array{0: Config, 1: SessionStore, 2: string, 3: RecordedOcrProvider} */
function v3Session(): array
{
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-test-' . bin2hex(random_bytes(8)), 'mistral_api_key' => 'test-placeholder']);
    $store = new SessionStore($config);
    $id = $store->create()['state']['id'];
    $ocr = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
    $texts = [];
    foreach ($ocr['documents'] as $document) $texts[$document['fileName']] = array_column($document['pages'], 'text');
    $provider = new RecordedOcrProvider();
    foreach (glob(dirname(__DIR__, 2) . '/reference/source-documents/example3-sd20260995/*.{pdf,PDF}', GLOB_BRACE) as $path) {
        $before = array_keys($store->read($id)['documents']);
        $state = (new Uploads($config, $store))->addFromPath($id, $path, basename($path), $store->read($id)['dataRevision'], false, substr(basename($path), 0, 5));
        $documentId = array_values(array_diff(array_keys($state['documents']), $before))[0];
        $document = $store->read($id)['documents'][$documentId];
        $provider->pagesByPath[realpath($store->directory($id) . '/documents/' . $document['storageName'])] = $texts[basename($path)];
    }
    return [$config, $store, $id, $provider];
}

function v3Drain(Pipeline $pipeline, SessionStore $store, string $id): array
{
    for ($i = 0; $i < 10; $i++) {
        $pipeline->tick(100, $id);
        $state = $store->read($id);
        if (!array_filter($state['jobs'], static fn(array $job): bool => in_array($job['status'], ['queued', 'running'], true))) return $state;
    }
    return $store->read($id);
}

test('v3 pipeline: upload -> parallel OCR -> ocr.json -> one model call -> mapping.json -> filled draft', function (): void {
    [$config, $store, $id, $ocrProvider] = v3Session();
    $mappingProvider = new RecordedMappingProvider();
    $pipeline = new Pipeline($config, $store, new MistralClient($config), $ocrProvider, $mappingProvider);
    $pipeline->start($id);
    $state = v3Drain($pipeline, $store, $id);
    same(1, $mappingProvider->calls);
    same(['completed', 'documents', null], [$state['fieldMapping']['status'], $state['phase'], $state['error']]);
    truth(is_file($store->directory($id) . '/ocr.json') && is_file($store->directory($id) . '/mapping.json'), 'Artifacts written');
    $mapping = json_decode((string) file_get_contents($store->directory($id) . '/mapping.json'), true);
    same(10, count($mapping['documentRecords']));
    $consignor = array_values(array_filter($state['draft']['parties'], static fn(array $p): bool => $p['role'] === 'consignor'))[0];
    same('Shandong Xilong Machinery Equipment Co. LTD', $consignor['name']);
    same('8483405900', $state['draft']['goods'][0]['commodityCode']);
    same(10, count($state['draft']['documents']));
    $view = $store->publicView($state);
    same(['completed', []], [$view['graphMappingOutcome'], $view['graphMappingFailures']]);
    same('completed', $view['graphProjection']['mappingResults']['outcome']);
    truth(!array_key_exists('graphMappingParts', $view) && !str_contains(json_encode($view['fieldMapping'], JSON_UNESCAPED_UNICODE), 'Tole bi street'), 'Summary without document text');
});

test('v3 retry of mapping reuses OCR caches and calls only the model again', function (): void {
    [$config, $store, $id, $ocrProvider] = v3Session();
    $mappingProvider = new RecordedMappingProvider();
    $pipeline = new Pipeline($config, $store, new MistralClient($config), $ocrProvider, $mappingProvider);
    $pipeline->start($id);
    v3Drain($pipeline, $store, $id);
    $ocrCalls = $ocrProvider->calls;
    $pipeline->start($id, true, true);
    $state = v3Drain($pipeline, $store, $id);
    same($ocrCalls, $ocrProvider->calls);
    same(2, $mappingProvider->calls);
    same('completed', $state['fieldMapping']['status']);
});

test('v3 model failure is an honest failed run: no field claimed not_found, retry offered, draft untouched', function (): void {
    [$config, $store, $id, $ocrProvider] = v3Session();
    $mappingProvider = new RecordedMappingProvider();
    $mappingProvider->failure = new ApiError('INVALID_MODEL_RESPONSE', 'Модель вернула невалидный JSON.', 502, ['provider' => 'mistral', 'model' => 'mistral-large-latest', 'requestBytes' => 94599, 'reason' => 'invalid_json']);
    $pipeline = new Pipeline($config, $store, new MistralClient($config), $ocrProvider, $mappingProvider);
    $pipeline->start($id);
    $state = v3Drain($pipeline, $store, $id);
    same(['failed', 'documents', 'MAPPING_INVALID_MODEL_RESPONSE'], [$state['fieldMapping']['status'], $state['phase'], $state['error']['code']]);
    $mapping = json_decode((string) file_get_contents($store->directory($id) . '/mapping.json'), true);
    same(['failed', [], 'invalid_json'], [$mapping['status'], $mapping['fields'], $mapping['error']['details']['reason']]);
    same(null, array_values(array_filter($state['draft']['parties'], static fn(array $p): bool => $p['role'] === 'consignor'))[0]['name']);
    $view = $store->publicView($state);
    same('failed', $view['graphMappingOutcome']);
    same(['INVALID_MODEL_RESPONSE', 'mistral-large-latest', 94599], [$view['graphMappingFailures'][0]['code'], $view['graphMappingFailures'][0]['mappingModel'], $view['graphMappingFailures'][0]['requestBytes']]);
    $mappingProvider->failure = null;
    $pipeline->start($id, true, true);
    same('completed', v3Drain($pipeline, $store, $id)['fieldMapping']['status']);
});

test('v3 transient provider failure is retried by the queue and ends as failed after the attempts', function (): void {
    [$config, $store, $id, $ocrProvider] = v3Session();
    $mappingProvider = new RecordedMappingProvider();
    $mappingProvider->failure = new ApiError('MISTRAL_TEMPORARY', 'Mistral временно недоступен.', 502, ['providerStatus' => 503]);
    $pipeline = new Pipeline($config, $store, new MistralClient($config), $ocrProvider, $mappingProvider);
    $pipeline->start($id);
    $state = v3Drain($pipeline, $store, $id);
    $job = array_values(array_filter($state['jobs'], static fn(array $j): bool => $j['kind'] === 'mapping'))[0];
    same(['queued', 'running'], [$job['status'], $state['fieldMapping']['status']]);
    $store->mutate($id, null, function (array $current): array { foreach ($current['jobs'] as &$j) if ($j['kind'] === 'mapping') { $j['attempts'] = 99; $j['nextAttemptAt'] = 0; } return $current; });
    $state = v3Drain($pipeline, $store, $id);
    same(['failed', 'MAPPING_MISTRAL_TEMPORARY'], [$state['fieldMapping']['status'], $state['error']['code']]);
});
