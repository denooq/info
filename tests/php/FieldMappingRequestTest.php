<?php
declare(strict_types=1);

use Customs\FieldMapping\FieldCatalog;
use Customs\FieldMapping\MappingRequestBuilder;

function sd20260995Ocr(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
}

test('field catalog targets extract/mixed graphs, skips not-applicable, calculated and graph 44, keeps document-backed sums', function (): void {
    $catalog = new FieldCatalog();
    $targets = $catalog->targets();
    $keys = array_map(static fn(array $t): string => $t['graphId'] . ':' . $t['field'], $targets);
    foreach (['2:party.name', '8:party.street', '14:party.taxId', '18:transport.registration', '20:declaration.deliveryCode', '22:declaration.invoiceCurrency', '22:declaration.invoiceTotal', '6:declaration.packageCount', '31:goods.description', '33:goods.commodityCode', '35:goods.grossMass', '38:goods.netMass', '42:goods.invoiceValue', '54:declaration.representativeContractNumber'] as $key) {
        truth(in_array($key, $keys, true), 'Missing target ' . $key);
    }
    foreach (['party.sameAsRole', 'goods.groupConfirmed', 'goods.packageIds', 'goods.ordinal'] as $field) {
        truth(!in_array($field, array_column($targets, 'field'), true), 'Unexpected target ' . $field);
    }
    $graphs = [];
    foreach ($catalog->graphs() as $graph) $graphs[$graph['id']] = $graph;
    foreach ($targets as $target) {
        truth(in_array($graphs[$target['graphId']]['fillMode'], ['extract', 'mixed'], true), 'Only extract/mixed graphs');
        truth($target['graphId'] !== '44', 'Graph 44 is built from documentRecords');
    }
    foreach ($graphs as $id => $graph) if (in_array($graph['fillMode'], ['not_applicable', 'calculated'], true)) truth(!in_array($id, array_column($targets, 'graphId'), true), 'Graph ' . $id . ' must not be requested');
    same(['transport', 'contract'], array_column($graphs['2']['priority'], 'role'));
    same('consignor', $graphs['2']['entityRole']);
});

test('request carries the full text of every recognized document and all targets, without priorities', function (): void {
    $ocr = sd20260995Ocr();
    $ocr['documents'][] = ['documentId' => 'x', 'documentCode' => '01401', 'documentName' => 'Сертификат', 'fileName' => 'failed.pdf', 'status' => 'failed', 'error' => null, 'provider' => null, 'model' => null, 'pages' => []];
    $builder = new MappingRequestBuilder();
    $targets = (new FieldCatalog())->targets();
    $json = $builder->user($ocr, $targets);
    $request = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    same(['goodsLines', 'documentRecords', 'candidates'], $request['tasks']);
    same(10, count($request['documents']));
    same(count($targets), count($request['fields']));
    same(['graphId', 'graph', 'field', 'label', 'type', 'scope'], array_slice(array_keys($request['fields'][0]), 0, 6));
    $modes = array_values(array_filter($request['fields'], static fn(array $field): bool => $field['field'] === 'transport.mode'));
    same('transportModes', $modes[0]['catalog']);
    same(['code' => '40', 'name' => 'Воздушный транспорт'], array_values(array_filter($request['catalogs']['transportModes'], static fn(array $entry): bool => $entry['code'] === '40'))[0]);
    truth(isset($request['catalogs']['deliveryTerms']) && !isset($request['catalogs']['countries']) && !isset($request['catalogs']['packages']), 'Only complete small catalogs are sent');
    truth(!str_contains($json, 'priority') && !str_contains($json, 'товаротранспортный документ >'), 'Priorities must not be sent');
    truth(!str_contains($json, '![img-'), 'Image placeholders are dropped');
    foreach ($ocr['documents'] as $document) {
        if ($document['status'] !== 'recognized') continue;
        foreach ($document['pages'] as $page) truth(str_contains($json, json_encode(\Customs\FieldMapping\DocumentLines::numbered($page['text']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 'Full page text of ' . $document['fileName']);
    }
    truth(str_contains($builder->system(), 'field-mapping-v7'), 'Prompt version');
});

test('targets split into declaration, parties and goods groups with their own tasks', function (): void {
    $groups = [];
    foreach ((new FieldCatalog())->targets() as $target) $groups[MappingRequestBuilder::group($target)][] = $target['graphId'];
    same(MappingRequestBuilder::GROUPS, array_keys(array_intersect_key(array_flip(MappingRequestBuilder::GROUPS), $groups)));
    truth(in_array('31', $groups['goods'], true) && in_array('2', $groups['parties'], true) && in_array('22', $groups['declaration'], true), 'Group membership');
    same(['goodsLines', 'candidates'], MappingRequestBuilder::groupTasks('goods'));
    same(['documentRecords', 'candidates'], MappingRequestBuilder::groupTasks('declaration'));
});

test('prompt v3 carries the field description rules and keeps the parties rule', function (): void {
    $system = (new MappingRequestBuilder())->system();
    same('field-mapping-v7', MappingRequestBuilder::PROMPT_VERSION);
    foreach (['transportLeg', 'Chargeable Weight', 'Flight No.', '"trailer": true', 'страну банка продавца', 'валюта цены договора', 'Для импорта лица 9 и 14 — это покупатель/импортёр', 'первого участка перевозки'] as $rule) {
        truth(str_contains($system, $rule), 'Missing prompt rule: ' . $rule);
    }
});

test('small code catalogs travel with the request: graph 30 gets the 12 goods locations, countries stay out', function (): void {
    $targets = array_values(array_filter((new FieldCatalog())->targets(), static fn(array $t): bool => in_array($t['graphId'], ['18', '30', '41'], true)));
    $request = json_decode((new MappingRequestBuilder())->user(sd20260995Ocr(), $targets), true, 512, JSON_THROW_ON_ERROR);
    same(12, count($request['catalogs']['goodsLocations']));
    same(['00', '99'], array_column($request['catalogs']['registrationCountries'], 'code'));
    truth(isset($request['catalogs']['nomenclatureUnits']) && !isset($request['catalogs']['countries']) && !isset($request['catalogs']['customsOffices']), 'Large catalogs are not sent');
});

test('EX-02-02, 08-02, 09-02, 15-03, 17-02, 29-02: the recognition examples are rules of the mapping prompt (the model itself is checked on the example bench)', function (): void {
    $prompt = (string) file_get_contents(Customs\FieldMapping\MappingRequestBuilder::PROMPT);
    foreach ([
        'EX-02-02' => 'Перевозчик (графа 16 CMR, Carrier) и экспедитор отправителем не являются',
        'EX-08-02' => 'Место разгрузки (графа 3 CMR, Delivery place) и Notify Party получателем не являются',
        'EX-09-02' => 'Банк, банковский агент и плательщик по платёжному документу этой стороной не являются',
        'EX-15-03' => 'Не страна транзита, не адрес перевозчика, не печать пункта пропуска',
        'EX-17-02' => 'не страна промежуточной перегрузки',
        'EX-29-02' => 'пункт пропуска в транзитной декларации 09013',
    ] as $example => $rule) same(true, str_contains($prompt, $rule), $example);
});
