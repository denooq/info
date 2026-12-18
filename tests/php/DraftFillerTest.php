<?php
declare(strict_types=1);

use Customs\Config;
use Customs\Domain\Draft;
use Customs\Domain\Registry;
use Customs\FieldMapping\DraftFiller;
use Customs\FieldMapping\MappingAssembler;
use Customs\FieldMapping\ResponseParser;
use Customs\Storage\SessionStore;

function fillerMapping(): array
{
    $ocr = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
    $json = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/model-reply-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR)['json'];
    $model = [...(new ResponseParser())->parse($json), 'usage' => [], 'model' => 'recorded', 'provider' => 'mistral', 'requests' => []];
    return (new MappingAssembler())->assemble($ocr, $model, '2026-12-03');
}

function fillerState(): array
{
    $store = new SessionStore(new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-test-' . bin2hex(random_bytes(8))]));
    return $store->create()['state'];
}

function fillerParty(array $state, string $role): array
{
    foreach ($state['draft']['parties'] as $party) if ($party['role'] === $role) return $party;
    throw new RuntimeException('No party ' . $role);
}

test('draft receives selected values with source evidence for parties, declaration, transport and goods', function (): void {
    $state = (new DraftFiller())->fill(fillerState(), fillerMapping());
    $draft = $state['draft'];
    same('Shandong Xilong Machinery Equipment Co. LTD', fillerParty($state, 'consignor')['name']);
    same('CN', fillerParty($state, 'consignor')['country']);
    // Graph 8: the contract and the invoice come before the waybills (DT-08 SRC-08-11), so the contract name stands.
    same('Товарищество с ограниченной ответственностью «GeoFix»', fillerParty($state, 'consignee')['name']);
    same('Tole bi street, building 49, office No. 1', fillerParty($state, 'consignee')['street']);
    $meta = $draft['fieldStates']['party/party-consignee/street'];
    same(['auto', true, true], [$meta['status'], $meta['conflict'], $meta['needsReview']]);
    same(['EXW', 'CNY'], [$draft['declaration']['deliveryCode'], $draft['declaration']['invoiceCurrency']]);
    same(1, $draft['declaration']['packageCount']);
    // Graph 18 is taken from the road waybill before the transit declaration (09013).
    same('553AID19', array_values(array_filter($draft['transports'], static fn(array $t): bool => $t['id'] === 'transport-arrival'))[0]['registration']);
    same(1, count($draft['goods']));
    $goods = $draft['goods'][0];
    same(['goods-1', '8483405900', 'CN', '108', '90', '33920', '3222329874'], [$goods['id'], $goods['commodityCode'], $goods['originCountry'], $goods['grossMass'], $goods['netMass'], $goods['invoiceValue'], $goods['article']]);
    $evidence = $state['evidence'][$draft['fieldStates']['goods/goods-1/grossMass']['evidenceIds'][0]];
    // Waybill and packing list share rank 1 of graph 35 and give the same 108 kg.
    same(['04131-УПАКОВОЧНЫЙ.pdf', 1, 'kind' => 'document'], [$evidence['documentName'], $evidence['page'], 'kind' => $evidence['kind']]);
    truth(is_string($evidence['documentId']) && str_contains($evidence['quote'], '108'), 'Evidence points to the packing list quote');
    $variants = array_values(array_filter($state['candidates'], static fn(array $c): bool => $c['address'] === 'goods/goods-1/article'));
    same(2, count($variants));
});

test('graph 22 total and graph 6 place count are derived by the existing graph defaults from the filled inputs', function (): void {
    $state = (new DraftFiller())->fill(fillerState(), fillerMapping());
    $draft = Customs\Domain\GraphDefaults::apply($state['draft']);
    same('33920.00', $draft['declaration']['invoiceTotal']);
    same(1, $draft['declaration']['packageCount']);
});

test('graph 44 gets ten records with number/date or н/д/today defaults', function (): void {
    $state = (new DraftFiller())->fill(fillerState(), fillerMapping());
    $records = [];
    foreach ($state['draft']['documents'] as $row) $records[$row['kind']] = $row;
    same(10, count($records));
    same(['SD20260995', '2026-10-28'], [$records['02016']['number'], $records['02016']['date']]);
    same(['н/д', '2026-10-22', []], [$records['04131']['number'], $records['04131']['date'], $records['04131']['goodsIds']]);
    $id = $records['04131']['id'];
    same(['default', 'auto'], [$state['draft']['fieldStates']["document/$id/number"]['status'], $state['draft']['fieldStates']["document/$id/date"]['status']]);
    same('Отгрузочный (упаковочный) лист', $records['04131']['name']);
});

test('manual values and manual graph 44 numbers survive a repeated mapping run; stale auto values are cleared', function (): void {
    $filler = new DraftFiller();
    $mapping = fillerMapping();
    $state = $filler->fill(fillerState(), $mapping);
    // The compact graph editor stores a manual party street this way.
    foreach ($state['draft']['parties'] as &$party) if ($party['id'] === 'party-consignee') $party['street'] = 'Коктем-1, 47, кв. 6';
    unset($party);
    $state['draft']['fieldStates']['party/party-consignee/street'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
    $packing = array_values(array_filter($state['draft']['documents'], static fn(array $row): bool => $row['kind'] === '04131'))[0]['id'];
    $state = (new Customs\Domain\GraphCodecs())->documentField($state, $packing, 'document.number', 'PL-77');
    $mapping['fields'] = array_map(static function (array $field): array {
        if ($field['graphId'] === '20' && $field['field'] === 'declaration.deliveryCode') { $field['selected'] = null; $field['status'] = 'not_found'; $field['candidates'] = []; }
        return $field;
    }, $mapping['fields']);
    $state = $filler->fill($state, $mapping);
    same('Коктем-1, 47, кв. 6', fillerParty($state, 'consignee')['street']);
    same('manual', $state['draft']['fieldStates']['party/party-consignee/street']['status']);
    same('PL-77', array_values(array_filter($state['draft']['documents'], static fn(array $row): bool => $row['id'] === $packing))[0]['number']);
    same(null, $state['draft']['declaration']['deliveryCode']);
    same(10, count($state['draft']['documents']));
    truth(count(array_filter($state['candidates'], static fn(array $c): bool => $c['address'] === 'party/party-consignee/street')) >= 2, 'Fresh variants remain available for the manual field');
});

test('a failed mapping leaves the draft untouched', function (): void {
    $state = fillerState();
    same($state, (new DraftFiller())->fill($state, MappingAssembler::failed(['code' => 'X', 'message' => 'x', 'details' => []], 'mistral', 'm')));
});

test('reconcile after a goods edit or file deletion keeps priority selections with several variants', function (): void {
    $state = (new DraftFiller())->fill(fillerState(), fillerMapping());
    $before = $state['draft']['fieldStates']['party/party-consignee/street'];
    $state = (new Customs\AI\CandidateMerger(new Registry()))->reconcile($state);
    same('Tole bi street, building 49, office No. 1', fillerParty($state, 'consignee')['street']);
    same($before, $state['draft']['fieldStates']['party/party-consignee/street']);
    same('108', $state['draft']['goods'][0]['grossMass']);
});

function liveMapping(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/mapping-sd20260995-live.json'), true, 512, JSON_THROW_ON_ERROR);
}

function variantsAt(array $state, string $address): array
{
    return array_values(array_filter($state['candidates'], static fn(array $c): bool => $c['address'] === $address));
}

test('variant key ignores case, repeated whitespace and the marks .,; only', function (): void {
    same(DraftFiller::valueKey('SHANDONG XILONG MACHINERY EQUIPMENT CO, LTD'), DraftFiller::valueKey('Shandong Xilong  Machinery Equipment Co. LTD'));
    same(DraftFiller::valueKey('108.00'), DraftFiller::valueKey('108.00'));
    truth(DraftFiller::valueKey('3222329874') !== DraftFiller::valueKey('3222320874'), 'Different articles stay different');
    truth(DraftFiller::valueKey('Co LTD') !== DraftFiller::valueKey('Co-LTD'), 'Other marks are significant');
});

test('equal values from several documents form one variant with every source', function (): void {
    $state = (new DraftFiller())->fill(fillerState(), liveMapping());
    $gross = variantsAt($state, 'goods/goods-1/grossMass');
    same(1, count($gross));
    same(3, count($gross[0]['evidenceIds']));
    same('108', $state['draft']['goods'][0]['grossMass']);
    $meta = $state['draft']['fieldStates']['goods/goods-1/grossMass'];
    same([false, false, 3], [$meta['conflict'], $meta['needsReview'], count($meta['evidenceIds'])]);
    same(1, count(array_filter(variantsAt($state, 'declaration/_/tradeCountry'), static fn(array $c): bool => $c['valid'])));
    $consignor = array_values(array_filter(variantsAt($state, 'party/party-consignor/name'), static fn(array $c): bool => $c['valid']));
    same(2, count($consignor));
    same('Shandong Xilong Machinery Equipment Co. LTD', fillerParty($state, 'consignor')['name']);
    same(2, count(variantsAt($state, 'goods/goods-1/article')));
    same(true, $state['draft']['fieldStates']['goods/goods-1/article']['conflict']);
});

test('an emptied manual field does not block autofill; a typed value still wins', function (): void {
    $filler = new DraftFiller();
    $state = fillerState();
    $state['draft']['fieldStates']['goods/goods-1/commodityCode'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
    $state = $filler->fill($state, liveMapping());
    same('8483405900', $state['draft']['goods'][0]['commodityCode']);
    same('auto', $state['draft']['fieldStates']['goods/goods-1/commodityCode']['status']);
    $state['draft']['goods'][0]['commodityCode'] = '8483409000';
    $state['draft']['fieldStates']['goods/goods-1/commodityCode'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
    $state = $filler->fill($state, liveMapping());
    same('8483409000', $state['draft']['goods'][0]['commodityCode']);
    same(1, count(variantsAt($state, 'goods/goods-1/commodityCode')));
});

test('graph 44 records get presentation code 1 unless the user chose another', function (): void {
    $state = (new DraftFiller())->fill(fillerState(), liveMapping());
    same(10, count($state['draft']['documents']));
    same(['1'], array_values(array_unique(array_column($state['draft']['documents'], 'presentationCode'))));
    $id = $state['draft']['documents'][0]['id'];
    $state = (new Customs\Domain\GraphCodecs())->documentField($state, $id, 'document.presentationCode', '2');
    $state = (new DraftFiller())->fill($state, liveMapping());
    same('2', array_values(array_filter($state['draft']['documents'], static fn(array $r): bool => $r['id'] === $id))[0]['presentationCode']);
});

test('a bilingual goods name keeps its Russian part only', function (): void {
    same('Эластичная соединительная муфта гидронасоса сталь/пластик', Customs\FieldMapping\DraftFiller::russianPart('COUPLING / Эластичная соединительная муфта гидронасоса сталь/пластик'));
    same('Муфта', Customs\FieldMapping\DraftFiller::russianPart('Муфта / COUPLING'));
    same('сталь/пластик', Customs\FieldMapping\DraftFiller::russianPart('сталь/пластик'));
    same('PUMP / HOSE', Customs\FieldMapping\DraftFiller::russianPart('PUMP / HOSE'));
});
