<?php
declare(strict_types=1);

use Customs\AI\Mapper;
use Customs\AI\MistralClient;
use Customs\AI\SourceManifest;
use Customs\Config;
use Customs\Domain\GraphMappingContract;
use Customs\Domain\Registry;

function graphMappingResponse(array $mapping): array
{
    return ['status' => 200, 'body' => json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($mapping, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20]], JSON_UNESCAPED_UNICODE)];
}

test('missing graph results receive no more than two repair calls', function (): void {
    $manifest = (new SourceManifest())->build([['documentId' => str_repeat('e', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-e', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Invoice ETHYL ACETATE']]]], 'sheets' => []]], 'session-missing-graph');
    $calls = 0;
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function () use (&$calls): array { $calls++; return graphMappingResponse(emptyGraphMapping()); }));
    $result = $mapper->request($manifest);
    same(3, $calls); same(2, $result['repairs']);
    truth(in_array('incomplete', array_column($result['mapping']['results'], 'status'), true));
});

test('mapping windows are measured from the complete serialized request and preserve every source', function (): void {
    $source = ['documentId' => str_repeat('d', 32), 'name' => 'bundle.pdf', 'contentHash' => 'hash-d', 'pages' => [['page' => 1, 'blocks' => []]], 'sheets' => []];
    for ($i = 0; $i < 30; $i++) $source['pages'][0]['blocks'][] = ['id' => 'p1-b' . $i, 'text' => str_repeat('Text ' . $i . ' ', 700)];
    $manifest = (new SourceManifest())->build([$source], 'session-window');
    $calls = []; $limit = 180000;
    $client = new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function (string $url, array $body) use (&$calls): array {
        $bytes = strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $input = json_decode($body['messages'][1]['content'], true, 256, JSON_THROW_ON_ERROR);
        $calls[] = ['bytes' => $bytes, 'sourceIds' => $input['searchWindow']['sourceIds']];
        return graphMappingResponse(emptyGraphMapping());
    });
    $mapper = new Mapper($client);
    $plan = $mapper->plan($manifest, $limit, 12);
    truth(count($plan) > 1);
    same(true, $plan[0]['completeBundle']);
    $expected = [];
    foreach ($plan as $window) {
        truth($window['requestBytes'] <= $limit);
        truth($window['repairReserveBytes'] >= 24_000);
        $expected = [...$expected, ...$window['sourceIds']];
        $result = $mapper->request($manifest, [], ['window' => $window, 'maxContextBytes' => $limit, 'maxRepairs' => 0]);
        same($window['requestBytes'], $result['inputBytes']);
    }
    same(30, count(array_unique($expected)));
    same(count($plan), count($calls));
    foreach ($calls as $call) truth($call['bytes'] <= $limit, 'the exact Mistral request body must fit the configured byte limit');
    same($expected, array_merge(...array_column($calls, 'sourceIds')));
});

test('bounded mapping repairs fit inside reserved request context', function (): void {
    $source = ['documentId' => str_repeat('a', 32), 'name' => 'bundle.pdf', 'contentHash' => 'hash-a', 'pages' => [['page' => 1, 'blocks' => []]], 'sheets' => []];
    for ($i = 0; $i < 30; $i++) $source['pages'][0]['blocks'][] = ['id' => 'p1-b' . $i, 'text' => str_repeat('Text ' . $i . ' ', 700)];
    $manifest = (new SourceManifest())->build([$source], 'session-repair-reserve');
    $calls = [];
    $client = new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function (string $url, array $body) use (&$calls): array {
        $input = json_decode($body['messages'][1]['content'], true, 256, JSON_THROW_ON_ERROR);
        $calls[] = ['bytes' => strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 'repair' => isset($input['repairRequest'])];
        return graphMappingResponse(emptyGraphMapping());
    });
    $mapper = new Mapper($client); $limit = 180_000;
    $window = $mapper->plan($manifest, $limit, 12)[0];
    truth($window['repairReserveBytes'] >= 24_000);
    $result = $mapper->request($manifest, [], ['window' => $window, 'maxContextBytes' => $limit, 'maxRepairs' => 1]);
    same(2, $result['calls']); same([false, true], array_column($calls, 'repair'));
    foreach ($calls as $call) truth($call['bytes'] <= $limit, 'initial and repair requests must fit the serialized byte limit');
});

test('an indivisible mapping source over the complete request limit fails with safe byte diagnostics', function (): void {
    $manifest = (new SourceManifest())->build([['documentId' => str_repeat('7', 32), 'name' => 'large.pdf', 'contentHash' => 'hash-large', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => str_repeat('A', 220000)]]]], 'sheets' => []]], 'session-large-source');
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), fn() => throw new RuntimeException('Planning must not call Mistral.')));
    try {
        $mapper->plan($manifest, 180000, 12);
        throw new RuntimeException('Expected the indivisible OCR block to exceed the configured limit.');
    } catch (Customs\Http\ApiError $error) {
        same('MAPPING_CONTEXT_LIMIT', $error->errorCode);
        truth($error->details['measuredBytes'] > $error->details['limitBytes']);
        same(180000, $error->details['limitBytes']);
    }
});

test('the configured mapping window cap refuses the bundle instead of omitting source units', function (): void {
    $source = ['documentId' => str_repeat('8', 32), 'name' => 'oversized-bundle.pdf', 'contentHash' => 'hash-oversized', 'pages' => [['page' => 1, 'blocks' => []]], 'sheets' => []];
    for ($i = 0; $i < 10; $i++) $source['pages'][0]['blocks'][] = ['id' => 'p1-b' . $i, 'text' => str_repeat('Unit ' . $i . ' ', 3000)];
    $manifest = (new SourceManifest())->build([$source], 'session-window-limit');
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), fn() => throw new RuntimeException('Planning must not call Mistral.')));
    try {
        $mapper->plan($manifest, 180000, 2);
        throw new RuntimeException('Expected the configured window cap to reject the complete plan.');
    } catch (Customs\Http\ApiError $error) {
        same('MAPPING_WINDOW_LIMIT', $error->errorCode);
        truth($error->details['requiredWindows'] > $error->details['limitWindows']);
    }
});

function emptyGraphMapping(): array
{
    return ['schemaVersion' => 'graph-mapping-v2', 'items' => [], 'results' => [], 'documentRecords' => [], 'dtsFacts' => [], 'referenceSelections' => [], 'catalogRequests' => [], 'contextRequests' => [], 'warnings' => []];
}

test('Mapper request contains all graphs, priorities and the complete source manifest', function (): void {
    $sourceId = SourceManifest::sourceId('session-a', str_repeat('a', 32), 'hash-a', ['page', 1, 'block', 'p1-b0']);
    $sources = [['documentId' => str_repeat('a', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-a', 'documentKind' => '04021', 'classifierVersion' => 'v1', 'sourceRole' => 'invoice', 'allowsNewGoods' => true, 'pages' => [['page' => 1, 'language' => 'en', 'blocks' => [['id' => 'p1-b0', 'sourceId' => $sourceId, 'text' => 'ETHYL ACETATE USD 37454.40']]]], 'sheets' => []]];
    $manifest = (new SourceManifest())->build($sources, 'session-a');
    $payload = emptyGraphMapping();
    $payload['items'][] = ['itemKey' => 'goods-1', 'description' => 'ETHYL ACETATE', 'evidence' => [['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE']]];
    $payload['results'][] = ['graphId' => '15', 'status' => 'no_match'];
    $payload['results'][] = ['graphId' => '31', 'itemKey' => 'goods-1', 'status' => 'found', 'values' => [['fieldId' => 'goods.description', 'valueType' => 'string', 'rawValue' => 'ETHYL ACETATE', 'normalizedValue' => 'ETHYL ACETATE', 'evidence' => [['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE']]]]];

    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function (string $url, array $body) use ($payload, $sourceId): array {
        same('https://api.mistral.ai/v1/chat/completions', $url);
        same('mistral-small-2603', $body['model']);
        same(['type' => 'json_object'], $body['response_format']);
        $input = json_decode($body['messages'][1]['content'], true, 256, JSON_THROW_ON_ERROR);
        same('source-manifest-v1', $input['sourceManifestVersion']);
        same(57, count($input['registry']['positions']));
        $graph20 = array_values(array_filter($input['registry']['positions'], fn(array $p): bool => $p['id'] === '20'))[0];
        same((new Customs\Domain\GraphRegistry())->graph('20')['priorities'], $graph20['priorities']);
        truth(count($input['registry']['auxiliaryDtsFields']) > 0);
        same(1, count($input['sources']));
        same($sourceId, $input['sources'][0]['sourceId']);
        same('invoice.pdf', $input['sources'][0]['name']);
        same('ETHYL ACETATE USD 37454.40', $input['sources'][0]['text']);
        same('document-stable-1', $input['knownDocumentRecords'][0]['key']);
        truth(!array_key_exists('fields', $input), 'The request must not be divided by technical field scopes.');
        truth(str_contains($body['messages'][0]['content'], 'всех переданных граф'));
        truth(str_contains($body['messages'][0]['content'], 'Верни напрямую один корректный JSON-объект'));
        truth(str_contains($body['messages'][0]['content'], 'Приоритеты задают порядок внимания'));
        truth(str_contains($body['messages'][0]['content'], 'Не возвращай код ТН ВЭД в query'));
        return graphMappingResponse($payload);
    }));
    $result = $mapper->request($manifest, [], ['maxRepairs' => 0, 'knownDocumentRecords' => [['key' => 'document-stable-1', 'values' => []]]]);
    same('ETHYL ACETATE', $result['mapping']['items'][0]['description']);
    same([$sourceId], $result['mapping']['results'][0]['searchedSourceIds']);
    same('not_found', $result['mapping']['results'][0]['status']);
    same([$sourceId], $result['mapping']['results'][1]['searchedSourceIds']);
    same(null, $result['mapping']['results'][1]['values'][0]['unit']);
    same(null, $result['mapping']['results'][1]['values'][0]['currency']);
    same(['prompt_tokens' => 10, 'completion_tokens' => 20], $result['usage']);
    same(Mapper::PROMPT_VERSION, $result['promptVersion']);
});

test('Mapper validates the decoded mapping against the full local graph contract', function (): void {
    $manifest = (new SourceManifest())->build([['documentId' => str_repeat('a', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-a', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Invoice']]]], 'sheets' => []]], 'session-wire-validation');
    $invalid = emptyGraphMapping();
    $invalid['results'][] = ['graphId' => '999', 'itemKey' => null, 'status' => 'not_found', 'values' => [], 'positionValue' => null, 'searchedSourceIds' => [], 'reason' => null];
    $calls = 0;
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function () use (&$calls, $invalid): array { $calls++; return graphMappingResponse($invalid); }));
    $result = $mapper->request($manifest);
    same(3, $calls);
    same('GRAPH_MAPPING_SCHEMA', $result['failureCode']);
    same('local_contract', $result['failureDetails']['schemaStage']);
    truth(in_array('graphId', $result['failureDetails']['dataPath'], true));
    truth(in_array('incomplete', array_column($result['mapping']['results'], 'status'), true));
});

test('Mapper losslessly normalizes service fields before full evidence and graph validation', function (): void {
    $manifest = (new SourceManifest())->build([[
        'documentId' => str_repeat('f', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-wire-normalization',
        'documentKind' => '04021', 'allowsNewGoods' => true,
        'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Invoice ETHYL ACETATE']]]], 'sheets' => [],
    ]], 'session-wire-normalization');
    $sourceId = $manifest['sources'][0]['pages'][0]['blocks'][0]['sourceId'];
    $mapping = emptyGraphMapping();
    $mapping['items'][] = ['itemKey' => 'goods-1', 'description' => 'ETHYL ACETATE', 'evidence' => [['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE']]];
    $mapping['results'][] = [
        'graphId' => 31,
        'itemKey' => 'goods-1',
        'status' => 'found',
        'values' => [[
            'fieldId' => 'goods.description', 'valueType' => 'string', 'rawValue' => 'ETHYL ACETATE',
            'normalizedValue' => 'ETHYL ACETATE', 'evidence' => ['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE'],
        ]],
        'sourceIds' => ['model-added-source-outside-session'],
    ];
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), fn() => graphMappingResponse($mapping)));
    $result = $mapper->request($manifest, [], ['maxRepairs' => 0]);

    same(null, $result['failureCode']);
    same('31', $result['mapping']['results'][0]['graphId']);
    same([$sourceId], $result['mapping']['results'][0]['searchedSourceIds']);
    truth(!array_key_exists('sourceIds', $result['mapping']['results'][0]));
    same([['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE']], $result['mapping']['results'][0]['values'][0]['evidence']);
    same(null, $result['mapping']['results'][0]['values'][0]['unit']);
    same(null, $result['mapping']['results'][0]['values'][0]['currency']);
});

test('Mapper repairs known protocol shape drift while keeping fact evidence strict', function (): void {
    $manifest = (new SourceManifest())->build([[
        'documentId' => str_repeat('e', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-known-shape-drift',
        'documentKind' => '04021', 'allowsNewGoods' => true,
        'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'ETHYL ACETATE gross mass 7 kg']]]], 'sheets' => [],
    ]], 'session-known-shape-drift');
    $sourceId = $manifest['sources'][0]['pages'][0]['blocks'][0]['sourceId'];
    $mapping = emptyGraphMapping();
    $mapping['schemaVersion'] = 'wrong-protocol-version';
    $mapping['results'][] = [
        'graphId' => 35, 'itemKey' => 'goods-1', 'status' => 'found',
        'values' => [[
            'fieldId' => 'model-invented-field-label', 'valueType' => 'text', 'rawValue' => '7 kg',
            'normalizedValue' => '7', 'unit' => 'kg', 'currency' => null,
            'evidence' => ['sourceId' => $sourceId, 'quote' => 'gross mass 7 kg'],
        ]],
        'positionValue' => null, 'searchedSourceIds' => [], 'reason' => null,
        'items' => [['itemKey' => 'goods-1', 'description' => 'ETHYL ACETATE', 'evidence' => ['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE']]],
    ];
    $mapping['warnings'] = [['kind' => 'note', 'text' => 'non-contract warning object']];
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), fn() => graphMappingResponse($mapping)));
    $result = $mapper->request($manifest, [], ['maxRepairs' => 0]);

    same(null, $result['failureCode']);
    same('graph-mapping-v2', $result['mapping']['schemaVersion']);
    same('goods-1', $result['mapping']['items'][0]['itemKey']);
    same('goods.grossMass', $result['mapping']['results'][0]['values'][0]['fieldId']);
    same('decimal', $result['mapping']['results'][0]['values'][0]['valueType']);
    same([], $result['mapping']['warnings']);
    truth(!array_key_exists('items', $result['mapping']['results'][0]));
});

test('Mapper keeps verified declaration values when other candidates in the same window are malformed', function (): void {
    $manifest = (new SourceManifest())->build([[
        'documentId' => str_repeat('c', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-partial-candidates',
        'documentKind' => '04021', 'allowsNewGoods' => true,
        'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'ANHUI RUIBAI NEW MATERIAL CO., LTD. Huaibei ETHYL ACETATE gross 27860 KGS']]]], 'sheets' => [],
    ]], 'session-partial-candidates');
    $sourceId = $manifest['sources'][0]['pages'][0]['blocks'][0]['sourceId'];
    $mapping = emptyGraphMapping();
    $mapping['items'][] = ['itemKey' => 'goods-1', 'description' => 'ETHYL ACETATE', 'evidence' => [['sourceId' => $sourceId, 'quote' => 'ETHYL ACETATE']]];
    $mapping['results'][] = [
        'graphId' => '2', 'itemKey' => null, 'status' => 'found', 'positionValue' => null,
        'values' => [
            ['fieldId' => 'party.name', 'valueType' => 'string', 'rawValue' => 'ANHUI RUIBAI NEW MATERIAL CO., LTD.', 'normalizedValue' => 'ANHUI RUIBAI NEW MATERIAL CO., LTD.', 'unit' => null, 'currency' => null, 'evidence' => [['sourceId' => $sourceId, 'quote' => 'ANHUI RUIBAI NEW MATERIAL CO., LTD.']]],
            ['fieldId' => 'party.city', 'valueType' => 'string', 'rawValue' => 'Huaibei', 'normalizedValue' => 'Huaibei', 'unit' => null, 'currency' => null, 'evidence' => [['sourceId' => $sourceId, 'quote' => 'Huaibei']]],
            ['fieldId' => 'party.unknown', 'valueType' => 'string', 'rawValue' => 'unsafe-binding', 'normalizedValue' => 'unsafe-binding', 'unit' => null, 'currency' => null, 'evidence' => [['sourceId' => $sourceId, 'quote' => 'unsafe-binding']]],
        ],
        'searchedSourceIds' => [], 'reason' => null, 'ruleSource' => 'model-added metadata',
    ];
    $mapping['results'][] = [
        'graphId' => '35', 'itemKey' => 'goods-1', 'status' => 'found', 'positionValue' => null,
        'values' => [['fieldId' => 'goods.grossMass', 'valueType' => 'decimal', 'rawValue' => null, 'normalizedValue' => '27860', 'unit' => 'kg', 'currency' => null, 'evidence' => [['sourceId' => $sourceId, 'quote' => 'gross 27860 KGS']]]],
        'searchedSourceIds' => [], 'reason' => null,
    ];
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), fn() => graphMappingResponse($mapping)));
    $result = $mapper->request($manifest, [], ['maxRepairs' => 0]);

    same('GRAPH_MAPPING_SCHEMA', $result['failureCode']);
    $sender = array_values(array_filter($result['mapping']['results'], static fn(array $row): bool => $row['graphId'] === '2'))[0];
    same(['party.name', 'party.city'], array_column($sender['values'], 'fieldId'));
    same('ANHUI RUIBAI NEW MATERIAL CO., LTD.', $sender['values'][0]['normalizedValue']);
    truth(!array_key_exists('ruleSource', $sender));
    $mass = array_values(array_filter($result['mapping']['results'], static fn(array $row): bool => $row['graphId'] === '35'))[0];
    same('incomplete', $mass['status']);
    same([], $mass['values']);
});

test('graph contract errors name safe unexpected properties and JSON types', function (): void {
    $contract = new GraphMappingContract();
    $mapping = emptyGraphMapping();
    $mapping['results'][] = [
        'graphId' => '15', 'itemKey' => null, 'status' => 'incomplete', 'values' => [],
        'positionValue' => null, 'searchedSourceIds' => [], 'reason' => null, 'extraModelField' => 'must not leak',
    ];
    try {
        $contract->validateResponse($mapping);
        throw new RuntimeException('Expected additional-property rejection.');
    } catch (Customs\Http\ApiError $error) {
        same('GRAPH_MAPPING_SCHEMA', $error->errorCode);
        same(['extraModelField'], $error->details['schemaAdditionalProperties']);
    }

    $mapping['results'][0]['graphId'] = 15;
    unset($mapping['results'][0]['extraModelField']);
    try {
        $contract->validateResponse($mapping);
        throw new RuntimeException('Expected graphId type rejection.');
    } catch (Customs\Http\ApiError $error) {
        same('integer', $error->details['schemaActualType']);
        same(['string'], $error->details['schemaExpectedType']);
    }

    $mapping['results'][0]['graphId'] = 'not-a-graph';
    try {
        $contract->validateResponse($mapping);
        throw new RuntimeException('Expected graph ID enum rejection.');
    } catch (Customs\Http\ApiError $error) {
        same('enum', $error->details['schemaKeyword']);
        truth(in_array('15', $error->details['schemaAllowedValues'], true));
    }
});

test('Mapper stops after two bounded citation repairs and reports an incomplete result', function (): void {
    $manifest = (new SourceManifest())->build([['documentId' => str_repeat('b', 32), 'name' => 'cmr.pdf', 'contentHash' => 'hash-b', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Gross 27860 kg']]]], 'sheets' => []]], 'session-b');
    $payload = emptyGraphMapping();
    $payload['items'][] = ['itemKey' => 'goods-1', 'description' => 'China', 'evidence' => [['sourceId' => 'src_' . str_repeat('f', 32), 'quote' => 'China']]];
    $calls = 0;
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function () use ($payload, &$calls): array { $calls++; return graphMappingResponse($payload); }));
    $result = $mapper->request($manifest);
    same(3, $calls);
    same('EVIDENCE_INVALID', $result['failureCode']);
    truth(in_array('incomplete', array_column($result['mapping']['results'], 'status'), true));
});

test('Mapper reports provider truncation as incomplete without a repair loop', function (): void {
    $manifest = (new SourceManifest())->build([['documentId' => str_repeat('c', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-c', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Invoice']]]], 'sheets' => []]], 'session-c');
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), fn() => ['status' => 200, 'body' => json_encode(['choices' => [['finish_reason' => 'length', 'message' => ['content' => '{}']]]]) ]));
    $result = $mapper->request($manifest);
    same(1, $result['calls']);
    same('MAPPING_OUTPUT_LIMIT', $result['failureCode']);
    truth(in_array('incomplete', array_column($result['mapping']['results'], 'status'), true));
});

test('source windows order official primary document types before their fallbacks', function (): void {
    $manifest = (new SourceManifest())->build([
        ['documentId' => str_repeat('f', 32), 'name' => 'contract.pdf', 'contentHash' => 'hash-f', 'documentKind' => '03011', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Contract data']]]], 'sheets' => []],
        ['documentId' => str_repeat('1', 32), 'name' => 'invoice.pdf', 'contentHash' => 'hash-1', 'documentKind' => '04021', 'pages' => [['page' => 1, 'blocks' => [['id' => 'p1-b0', 'text' => 'Invoice data']]]], 'sheets' => []],
    ], 'session-priority');
    $mapper = new Mapper(new MistralClient(new Config(['mistral_api_key' => 'test-placeholder']), function (string $url, array $body): array {
        $input = json_decode($body['messages'][1]['content'], true, 256, JSON_THROW_ON_ERROR);
        same('04021', $input['sources'][0]['documentKind']);
        same('03011', $input['sources'][1]['documentKind']);
        return graphMappingResponse(emptyGraphMapping());
    }));
    $mapper->request($manifest, [], ['maxRepairs' => 0]);
});
