<?php
declare(strict_types=1);

use Customs\Domain\CompactGraphs;
use Customs\Domain\Draft;
use Customs\Domain\GraphDefaults;
use Customs\Domain\GraphProjection;
use Customs\Domain\Registry;
use Customs\Domain\ReviewValidator;
use Customs\FieldMapping\DraftFiller;
use Customs\FieldMapping\FieldCatalog;

function falseWarningsState(): array
{
    return ['draft' => (new Draft(new Registry()))->empty(), 'dataRevision' => 1, 'calculation' => null, 'candidates' => [], 'evidence' => []];
}

test('printed names and synonyms of code fields resolve to the catalog code', function (): void {
    $method = new ReflectionMethod(DraftFiller::class, 'draftValue');
    $value = fn(string $field, string $printed, ?string $normalized = null) => $method->invoke(new DraftFiller(), 'code', (new Registry())->field($field), ['value' => $printed, 'normalized' => $normalized]);
    same('40', $value('transport.mode', 'AIR'));
    same('40', $value('transport.mode', 'Air Waybill', '40'));
    same('EXW', $value('declaration.deliveryCode', 'Ex Works'));
    same('DPU', $value('declaration.deliveryCode', 'DPU Almaty', 'dpu'));
    same('CN', $value('declaration.dispatchCountry', 'China'));
});

test('catalogs of transport modes, delivery terms and currencies are complete', function (): void {
    $lists = Registry::resource('catalogs')['lists'];
    foreach (['EXW', 'FCA', 'FAS', 'FOB', 'CFR', 'CIF', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP'] as $code) truth(in_array($code, array_column($lists['deliveryTerms'], 'code'), true), $code);
    same(['10', '20', '30', '31', '32', '40', '50', '71', '72', '80', '90', '99'], array_column($lists['transportModes'], 'code'));
    foreach (['KZT', 'USD', 'EUR', 'CNY', 'RUB', 'GBP', 'JPY', 'KGS', 'UZS', 'TRY', 'AED'] as $code) truth(in_array($code, array_column($lists['currencies'], 'code'), true), $code);
    truth(!in_array('BYR', array_column($lists['currencies'], 'code'), true), 'retired currency');
    same([], (new Customs\Domain\Normalizer())->issues((new Registry())->field('declaration.deliveryCode'), 'EXW'));
});

test('a transport mode that is not a code gives way to the code of the air waybill in graphs 25 and 26', function (): void {
    $draft = falseWarningsState()['draft'];
    $draft['documents'][] = ['id' => 'doc-awb', 'kind' => '02017', 'number' => '1', 'date' => null, 'goodsIds' => []];
    foreach ($draft['transports'] as &$row) { $row['mode'] = 'AIR'; $draft['fieldStates'][Draft::address('transport', $row['id'], 'mode')] = ['status' => 'auto', 'evidenceIds' => ['e']]; }
    unset($row);
    $draft = GraphDefaults::apply($draft);
    foreach ($draft['transports'] as $row) same('40', $row['mode']);
    $draft['transports'][0]['mode'] = 'AIR'; $draft['fieldStates'][Draft::address('transport', $draft['transports'][0]['id'], 'mode')] = ['status' => 'manual'];
    same('AIR', GraphDefaults::apply($draft)['transports'][0]['mode']);
});

test('graph 16 follows the origin countries of the goods and is not searched by the AI', function (): void {
    $state = falseWarningsState();
    $state['draft']['goods'][0]['originCountry'] = 'CN';
    $item = (new CompactGraphs())->item($state, '16', null);
    same('readonly', $item['kind']); same('CN — КИТАЙ', $item['value']);
    same('CN', GraphDefaults::apply($state['draft'])['declaration']['originCountry']);
    $state['draft']['goods'][1] = [...$state['draft']['goods'][0], 'id' => 'goods-2', 'originCountry' => 'DE'];
    same('РАЗНЫЕ', (new CompactGraphs())->item($state, '16', null)['value']);
    same(null, GraphDefaults::apply($state['draft'])['declaration']['originCountry']);
    $graph = array_values(array_filter((new GraphProjection())->project($state)['graphs'], fn(array $g): bool => $g['id'] === '16'))[0];
    same('РАЗНЫЕ', $graph['displayValue']['name']);
    truth(!in_array('16', array_column((new FieldCatalog())->targets(), 'graphId'), true), 'graph 16 is not a mapping target');
});

test('the invoice piece count stays when the tariff sets the additional unit 796', function (): void {
    $state = falseWarningsState();
    $state['draft']['goods'][0]['commodityCode'] = '8483608000';
    $state['draft']['goods'][0]['additionalQuantity'] = '1';
    $state['draft']['fieldStates']['goods/goods-1/additionalQuantity'] = ['status' => 'auto', 'evidenceIds' => ['invoice-1']];
    $state = (new Customs\Domain\TariffDefaults())->apply($state);
    same('796', $state['draft']['goods'][0]['additionalUnit']);
    same('1', $state['draft']['goods'][0]['additionalQuantity']);
    $other = falseWarningsState();
    $other['draft']['goods'][0]['additionalQuantity'] = '5';
    $other['draft']['goods'][0]['commodityCode'] = '8483608000';
    $other['draft']['fieldStates']['goods/goods-1/additionalQuantity'] = ['status' => 'manual'];
    $other = (new Customs\Domain\TariffDefaults())->apply($other);
    same(null, $other['draft']['goods'][0]['additionalQuantity']);
});

test('the invoice piece count also stays when the AI wrote the document unit "pcs" first', function (): void {
    $state = falseWarningsState();
    $state['draft']['goods'][0]['commodityCode'] = '8483608000';
    $state['draft']['goods'][0]['additionalQuantity'] = '1';
    $state['draft']['goods'][0]['additionalUnit'] = 'pcs';
    $state['draft']['fieldStates']['goods/goods-1/additionalQuantity'] = ['status' => 'auto', 'evidenceIds' => ['invoice-1']];
    $state['draft']['fieldStates']['goods/goods-1/additionalUnit'] = ['status' => 'auto', 'evidenceIds' => ['invoice-1']];
    $state = (new Customs\Domain\TariffDefaults())->apply($state);
    same('796', $state['draft']['goods'][0]['additionalUnit']);
    same('1', $state['draft']['goods'][0]['additionalQuantity']);
});

test('calculation fields default to no statistical additions, no excise and confirmed standard import', function (): void {
    $state = falseWarningsState();
    $state['draft']['goods'][0]['commodityCode'] = '8483608000';
    $state['draft'] = GraphDefaults::apply($state['draft']);
    $state = (new Customs\Domain\TariffDefaults())->apply($state);
    $goods = $state['draft']['goods'][0];
    same(['0', '0', false, true], [$goods['statisticalAddition'], $goods['statisticalDeduction'], $goods['exciseApplicable'], $goods['tariffConfirmed']]);
    foreach (['statisticalAddition', 'statisticalDeduction', 'exciseApplicable', 'tariffConfirmed'] as $key) same('profile', $state['draft']['fieldStates']['goods/goods-1/' . $key]['status']);
    $edited = (new Draft(new Registry()))->edit($state, 'goods.statisticalAddition', 'goods-1', '150');
    same('150', GraphDefaults::apply($edited['draft'])['goods'][0]['statisticalAddition']);
});

test('a filled graph with document variants is no conflict while an empty one still is', function (): void {
    $state = falseWarningsState();
    foreach (['invoice' => 'ALPHA', 'contract' => 'BETA'] as $document => $name) {
        $state['evidence'][$document] = ['documentId' => $document, 'documentName' => $document, 'page' => 1, 'quote' => $name];
        $state['candidates'][$document] = ['id' => $document, 'address' => 'party/party-consignee/name', 'fieldId' => 'party.name', 'entityId' => 'party-consignee', 'valid' => true, 'value' => $name, 'evidenceIds' => [$document]];
    }
    same('conflict', (new CompactGraphs())->item($state, '8', null)['status']);
    $state['fieldMapping'] = ['status' => 'completed'];
    foreach ($state['draft']['parties'] as &$party) if ($party['role'] === 'consignee') $party['name'] = 'ALPHA';
    unset($party);
    $state['draft']['fieldStates']['party/party-consignee/name'] = ['status' => 'auto', 'evidenceIds' => ['invoice'], 'conflict' => true, 'needsReview' => true];
    $item = (new CompactGraphs())->item($state, '8', null);
    same('auto', $item['status']); same(2, count($item['choices']));
    $graph8 = array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === '8' && $e['code'] === 'CONFLICT');
    same([], array_values($graph8));
});
