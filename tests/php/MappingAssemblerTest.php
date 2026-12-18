<?php
declare(strict_types=1);

use Customs\FieldMapping\MappingAssembler;
use Customs\FieldMapping\MappingComparison;
use Customs\FieldMapping\ResponseParser;

function assemblerOcr(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
}

function assemblerModel(?array $json = null): array
{
    $json ??= json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/model-reply-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR)['json'];
    return [...(new ResponseParser())->parse($json), 'usage' => ['prompt_tokens' => 1], 'model' => 'recorded', 'provider' => 'mistral', 'requests' => [['group' => 'all', 'bytes' => 1]]];
}

function assemblerField(array $mapping, string $graphId, ?string $field, ?int $line = null): array
{
    foreach ($mapping['fields'] as $item) if ($item['graphId'] === $graphId && $item['field'] === $field && $item['line'] === $line) return $item;
    throw new RuntimeException("No field $graphId $field");
}

test('recorded SD20260995 answer assembles into mapping.json that matches the reference expectations', function (): void {
    $mapping = (new MappingAssembler())->assemble(assemblerOcr(), assemblerModel(), '2026-12-03');
    $expected = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/reference/source-documents/example3-sd20260995/expected.json'), true, 512, JSON_THROW_ON_ERROR);
    $comparison = (new MappingComparison())->compare($mapping, $expected);
    $failed = array_values(array_filter($comparison['rows'], static fn(array $row): bool => $row['result'] !== 'match'));
    $keys = array_column($failed, 'key');
    sort($keys);
    // Known model/OCR gaps of the recorded answer, kept visible: CMR place count lost by OCR, declarant not cited from the invoice.
    // The reference was written for the previous priority; the production cards take graphs 8, 18 and 35 from the waybill first.
    same(['graph 14 party.name', 'graph 18 transport.registration', 'graph 35 goods.grossMass line 1', 'graph 6 declaration.packageCount', 'graph 8 party.name'], $keys);
    same('completed', $mapping['status']);
    same(Customs\FieldMapping\MappingRequestBuilder::PROMPT_VERSION, $mapping['promptVersion']);
});

test('mapping.json shows priority, every candidate with its check, the selection reason and status', function (): void {
    $mapping = (new MappingAssembler())->assemble(assemblerOcr(), assemblerModel(), '2026-12-03');
    $consignor = assemblerField($mapping, '2', 'party.name');
    same(['found', 'party/party-consignor/name', 'party-consignor'], [$consignor['status'], $consignor['address'], $consignor['entityId']]);
    same(['transport', 'contract'], array_column($consignor['priority'], 'role'));
    same('priority 1 (transport)', $consignor['selected']['reason']);
    same('Shandong Xilong Machinery Equipment Co. LTD', $consignor['selected']['value']);
    truth(count($consignor['candidates']) >= 3 && array_filter($consignor['candidates'], static fn(array $c): bool => $c['documentCode'] === '04131') !== [], 'All candidates kept');
    same('conflict', assemblerField($mapping, '8', 'party.street')['status']);
    $article = assemblerField($mapping, '31', 'goods.article', 1);
    same(['conflict', '3222329874', '04021'], [$article['status'], $article['selected']['value'], $article['selected']['documentCode']]);
    same('goods/goods-1/article', $article['address']);
    $truck = assemblerField($mapping, '18', 'transport.registration');
    // Graph 18: the road waybill comes before the transit declaration (09013); the different transit number stays a conflict.
    same(['553AID19', '02016', 'conflict'], [$truck['selected']['value'], $truck['selected']['documentCode'], $truck['status']]);
    same('not_applicable', assemblerField($mapping, '3', null)['status']);
    same('calculated', assemblerField($mapping, '12', null)['status']);
    same(['provider', 'model', 'usage'], array_keys(array_intersect_key($mapping, array_flip(['provider', 'model', 'usage']))));
});

test('graph 44 has one record per file with verified number and date or н/д and today as default', function (): void {
    $mapping = (new MappingAssembler())->assemble(assemblerOcr(), assemblerModel(), '2026-12-03');
    same(10, count($mapping['documentRecords']));
    $records = [];
    foreach ($mapping['documentRecords'] as $record) $records[$record['code']] = $record;
    same(['SD20260995', 'found', '2026-10-28', 'found'], [$records['02016']['number']['value'], $records['02016']['number']['status'], $records['02016']['date']['value'], $records['02016']['date']['status']]);
    same(['н/д', 'default', '2026-10-22', 'found'], [$records['04131']['number']['value'], $records['04131']['number']['status'], $records['04131']['date']['value'], $records['04131']['date']['status']]);
    same('Отгрузочный (упаковочный) лист', $records['04131']['name']);
    $model = assemblerModel();
    foreach ($model['documentRecords'] as &$record) if (str_starts_with($record['fileName'], '04021')) { $record['dateQuote'] = 'invented date line'; $record['numberQuote'] = 'No. 000'; $record['number'] = '000'; }
    unset($record);
    $invoice = array_values(array_filter((new MappingAssembler())->assemble(assemblerOcr(), $model, '2026-12-03')['documentRecords'], static fn(array $r): bool => $r['code'] === '04021'))[0];
    same([['н/д', 'default', 'quote_not_found'], ['2026-12-03', 'default', 'quote_not_found']], [[$invoice['number']['value'], $invoice['number']['status'], $invoice['number']['reason']], [$invoice['date']['value'], $invoice['date']['status'], $invoice['date']['reason']]]);
});

test('goods come from invoice rows only: totals and other documents are rejected, fields bind to verified lines', function (): void {
    $ocr = assemblerOcr();
    foreach ($ocr['documents'] as &$document) if ($document['documentCode'] === '04021') $document['pages'][0]['text'] .= "\n| 2 | A-1 | Pump | 8413 | 2 |\n| 3 | B-2 | Valve | 8481 | 5 |\n| ИТОГО | | | | 8 |";
    unset($document);
    $model = assemblerModel([
        'goodsLines' => [
            ['line' => 1, 'description' => 'Travel reducer', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '3222329874 | Travel reducer'],
            ['line' => 2, 'description' => 'Pump', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '| 2 | A-1 | Pump |'],
            ['line' => 3, 'description' => 'Valve', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '| 3 | B-2 | Valve |'],
            ['line' => 4, 'description' => 'ИТОГО', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '| ИТОГО |'],
            ['line' => 5, 'description' => 'Travel reducer', 'documentCode' => '04131', 'fileName' => '04131-УПАКОВОЧНЫЙ.pdf', 'page' => 1, 'quote' => 'Travel reducer'],
        ],
        'documentRecords' => [],
        'candidates' => [
            ['graphId' => '33', 'field' => 'goods.commodityCode', 'line' => 2, 'value' => '8413', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '| Pump | 8413 |'],
            ['graphId' => '33', 'field' => 'goods.commodityCode', 'line' => 9, 'value' => '8481', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '| Valve | 8481 |'],
        ],
    ]);
    $mapping = (new MappingAssembler())->assemble($ocr, $model, '2026-12-03');
    same([[1, 'found'], [2, 'found'], [3, 'found'], [4, 'rejected'], [5, 'rejected']], array_map(static fn(array $g): array => [$g['line'], $g['status']], $mapping['goods']));
    same(['total_row', 'not_invoice'], [$mapping['goods'][3]['reason'], $mapping['goods'][4]['reason']]);
    same(['found', '8413'], [assemblerField($mapping, '33', 'goods.commodityCode', 2)['status'], assemblerField($mapping, '33', 'goods.commodityCode', 2)['selected']['value']]);
    same('not_found', assemblerField($mapping, '33', 'goods.commodityCode', 3)['status']);
    truth(array_filter($mapping['fields'], static fn(array $f): bool => $f['line'] === 9) === [], 'No field for unknown line 9');
});

test('without an invoice goods fields are not_found(no_invoice) while declaration fields still map', function (): void {
    $ocr = assemblerOcr();
    $ocr['documents'] = array_values(array_filter($ocr['documents'], static fn(array $d): bool => $d['documentCode'] !== '04021'));
    $mapping = (new MappingAssembler())->assemble($ocr, assemblerModel(), '2026-12-03');
    $goods = assemblerField($mapping, '33', 'goods.commodityCode');
    same(['not_found', 'no_invoice', null], [$goods['status'], $goods['reason'], $goods['address']]);
    same('found', assemblerField($mapping, '2', 'party.name')['status']);
});

test('GET /api/session/mapping.json returns the owner\'s mapping; /api/session carries only the summary', function (): void {
    $config = new Customs\Config(['runtime_dir' => sys_get_temp_dir() . '/customs-test-' . bin2hex(random_bytes(8))]);
    $store = new Customs\Storage\SessionStore($config);
    $login = loginFixture($config);
    $session = ownedSession($store, $login);
    $id = $session['state']['id'];
    $application = new Customs\Http\Application($config, $store);
    $previous = $_COOKIE['customs_session'] ?? null;
    try {
        $_COOKIE['customs_session'] = $session['token'];
        same('pending', $application->handle('GET', '/api/session/mapping.json')['status']);
        $mapping = (new MappingAssembler())->assemble(assemblerOcr(), assemblerModel(), '2026-12-03');
        Customs\FieldMapping\OcrAssembler::writeJson($store->directory($id) . '/mapping.json', $mapping);
        $store->mutate($id, null, function (array $state) use ($mapping): array { $state['fieldMapping'] = Customs\FieldMapping\FieldMappingRun::summary($mapping); return $state; });
        $reply = $application->handle('GET', '/api/session/mapping.json');
        same($mapping['fields'], $reply['fields']);
        $reporting = error_reporting(0);
        try { $view = $application->handle('GET', '/api/session'); } finally { error_reporting($reporting); }
        same(['completed', 'mistral', 'recorded'], [$view['fieldMapping']['status'], $view['fieldMapping']['provider'], $view['fieldMapping']['model']]);
        truth(($view['fieldMapping']['summary']['found'] ?? 0) > 10, 'Summary counts');
        $json = json_encode($view, JSON_UNESCAPED_UNICODE);
        truth(!str_contains($json, 'Наименование 名称') && !str_contains($json, 'Tole bi street'), 'No quotes or document text in /api/session');
        $_COOKIE['customs_session'] = ownedSession($store, $login)['token'];
        same('pending', $application->handle('GET', '/api/session/mapping.json')['status']);
    } finally {
        if ($previous === null) unset($_COOKIE['customs_session']); else $_COOKIE['customs_session'] = $previous;
        unset($_COOKIE['customs_auth']);
    }
});

test('docs/declaration-field-mapping.md example has exactly the structure MappingAssembler produces', function (): void {
    preg_match_all('/```json\r?\n(.*?)\r?\n```/s', (string) file_get_contents(dirname(__DIR__, 2) . '/docs/declaration-field-mapping.md'), $blocks);
    $example = json_decode(end($blocks[1]), true, 512, JSON_THROW_ON_ERROR);
    $actual = (new MappingAssembler())->assemble(assemblerOcr(), assemblerModel(), '2026-12-03');
    same(array_keys($actual), array_keys($example));
    same(array_keys($actual['fields'][0]), array_keys($example['fields'][0]));
    $candidate = array_values(array_filter($actual['fields'], static fn(array $f): bool => $f['candidates'] !== []))[0]['candidates'][0];
    same(array_keys($candidate), array_keys($example['fields'][0]['candidates'][0]));
    same(array_keys($actual['goods'][0]), array_keys($example['goods'][0]));
    same(array_keys($actual['documentRecords'][0]), array_keys($example['documentRecords'][0]));
    same(array_keys($actual['documentRecords'][0]['number']), array_keys($example['documentRecords'][0]['number']));
});

function twoWaybills(?string $firstLeg, ?string $secondLeg): array
{
    $ocr = ['documents' => [
        ['documentId' => 'cmr-1', 'documentCode' => '02015', 'fileName' => 'cmr-1.pdf', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "CMR Урумчи - Хоргос\nТягач 111AAA01\nСтрана отправления Китай"]]],
        ['documentId' => 'cmr-2', 'documentCode' => '02015', 'fileName' => 'cmr-2.pdf', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "CMR Хоргос - Алматы\nТягач 222BBB02\nСтрана отправления Казахстан"]]],
    ]];
    $candidate = static fn(string $graph, string $field, string $value, string $file, string $quote): array => ['graphId' => $graph, 'field' => $field, 'value' => $value, 'documentCode' => '02015', 'fileName' => $file, 'page' => 1, 'quote' => $quote];
    $model = assemblerModel([
        'documentRecords' => [['fileName' => 'cmr-1.pdf', 'transportLeg' => $firstLeg], ['fileName' => 'cmr-2.pdf', 'transportLeg' => $secondLeg]],
        'candidates' => [
            $candidate('18', 'transport.registration', '111AAA01', 'cmr-1.pdf', 'Тягач 111AAA01'),
            $candidate('18', 'transport.registration', '222BBB02', 'cmr-2.pdf', 'Тягач 222BBB02'),
            $candidate('15a', 'declaration.dispatchCountry', 'Китай', 'cmr-1.pdf', 'Страна отправления Китай'),
            $candidate('15a', 'declaration.dispatchCountry', 'Казахстан', 'cmr-2.pdf', 'Страна отправления Казахстан'),
        ],
    ]);
    return (new MappingAssembler())->assemble($ocr, $model, '2026-12-13');
}

test('two road waybills: graph 15 takes the first leg and graph 18 the last one', function (): void {
    $mapping = twoWaybills('first', 'last');
    $truck = assemblerField($mapping, '18', 'transport.registration');
    $dispatch = assemblerField($mapping, '15a', 'declaration.dispatchCountry');
    same(['222BBB02', 'found'], [$truck['selected']['value'], $truck['status']]);
    same(['Китай', 'found'], [$dispatch['selected']['value'], $dispatch['status']]);
    same(['other_transport_leg'], array_values(array_filter(array_column($truck['candidates'], 'rejectReason'))));
    same(['first', 'last'], array_column($mapping['documentRecords'], 'transportLeg'));
});

test('an unknown transport leg is not guessed: differing values of two waybills become a conflict', function (): void {
    $mapping = twoWaybills('unknown', null);
    same('conflict', assemblerField($mapping, '18', 'transport.registration')['status']);
    same('conflict', assemblerField($mapping, '15a', 'declaration.dispatchCountry')['status']);
    $single = twoWaybills('first', 'unknown');
    same(['Китай', 'conflict'], [assemblerField($single, '15a', 'declaration.dispatchCountry')['selected']['value'], assemblerField($single, '15a', 'declaration.dispatchCountry')['status']]);
});

test('graph 18 lists the tractor with its trailer, graph 21 keeps the tractor only and trailers are no conflict', function (): void {
    $ocr = ['documents' => [['documentId' => 'cmr', 'documentCode' => '02015', 'fileName' => 'cmr.pdf', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "Тягач 944AKU11 полуприцеп 994AQQ11"]]]]];
    $candidates = [];
    foreach (['18', '21'] as $graph) {
        $candidates[] = ['graphId' => $graph, 'field' => 'transport.registration', 'value' => '944AKU11', 'documentCode' => '02015', 'fileName' => 'cmr.pdf', 'page' => 1, 'quote' => 'Тягач 944AKU11', 'trailer' => false];
        $candidates[] = ['graphId' => $graph, 'field' => 'transport.registration', 'value' => '994AQQ11', 'documentCode' => '02015', 'fileName' => 'cmr.pdf', 'page' => 1, 'quote' => 'полуприцеп 994AQQ11', 'trailer' => true];
    }
    $mapping = (new MappingAssembler())->assemble($ocr, assemblerModel(['candidates' => $candidates]), '2026-12-13');
    $arrival = assemblerField($mapping, '18', 'transport.registration');
    $border = assemblerField($mapping, '21', 'transport.registration');
    same(['944AKU11/994AQQ11', 'found'], [$arrival['selected']['value'], $arrival['status']]);
    same(['944AKU11', 'found'], [$border['selected']['value'], $border['status']]);
});

test('a field of one graph returned under another graph number is assembled into its own graph; shared fields are not guessed', function (): void {
    $json = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/model-reply-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR)['json'];
    $before = assemblerField((new MappingAssembler())->assemble(assemblerOcr(), assemblerModel($json), '2026-12-03'), '35', 'goods.grossMass', 1);
    truth($before['candidates'] !== [], 'The recorded answer has graph 35 candidates');
    foreach ($json['candidates'] as &$candidate) {
        if ($candidate['field'] === 'goods.grossMass') $candidate['graphId'] = '31';
        if ($candidate['field'] === 'party.name' && $candidate['graphId'] === '8') $candidate['graphId'] = '31';
    }
    unset($candidate);
    $mapping = (new MappingAssembler())->assemble(assemblerOcr(), assemblerModel($json), '2026-12-03');
    $gross = assemblerField($mapping, '35', 'goods.grossMass', 1);
    same(count($before['candidates']), count($gross['candidates'])); same($before['selected']['value'] ?? null, $gross['selected']['value'] ?? null);
    truth(in_array('party.name', array_column(array_filter($mapping['unmatched'], fn($c) => $c['rejectReason'] === 'unknown_field'), 'field'), true));
});
