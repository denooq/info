<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Draft;
use Customs\Domain\Facts;
use Customs\Domain\GraphDefaults;
use Customs\Domain\GraphEdits;
use Customs\Domain\Registry;

test('graph 17/17а (DT-17 §8): KZ by default for import, the user may choose another country', function (): void {
    $s = completeDraftState();
    unset($s['draft']['fieldStates']['declaration/_/destinationCountry']);
    $s['draft']['declaration']['destinationCountry'] = null;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same('KZ', $s['draft']['declaration']['destinationCountry']);
    $s = (new Draft(new Registry()))->edit($s, 'declaration.destinationCountry', null, 'KG');
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same('KG', $s['draft']['declaration']['destinationCountry']);
});

test('graph 29 (DT-29 §8): offices chosen in the lookup, one point per line; the first point fills the office fields', function (): void {
    $s = completeDraftState();
    $s = (new GraphEdits())->edit($s, '29', null, "55301; KZ; Т/П «ЖЕТІСУ» (39855301)\n50404; KZ; Т/П «ХРОМТАУ» (39850404)");
    same(['55301', 'KZ', 'Т/П «ЖЕТІСУ» (39855301)'], [$s['draft']['declaration']['borderOfficeCode'], $s['draft']['declaration']['borderOfficeCountry'], $s['draft']['declaration']['borderOfficeName']]);
    same('manual', $s['draft']['fieldStates']['declaration/_/borderOfficeCode']['status']);
    same(2, count(explode("\n", $s['draft']['graphTexts']['graph/29/_']['value'])));
});

test('XML: a foreign AEO number in graph 2 and several points of graph 29 have no branch in the sample XML', function (): void {
    $s = completeDraftState();
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $xml = new Customs\Export\XmlProfiles();
    $xml->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]);
    $s['draft']['graphTexts']['graph/2/_'] = ['value' => "SUPPLIER-1 CO., LTD.\n№ CN-AEO-0001", 'status' => 'manual', 'evidenceIds' => []];
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => $xml->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]));
    unset($s['draft']['graphTexts']['graph/2/_']);
    $s = (new GraphEdits())->edit($s, '29', null, "55301; KZ; Т/П «ЖЕТІСУ» (39855301)\n50404; KZ; Т/П «ХРОМТАУ» (39850404)");
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => $xml->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]));
});

test('graph 18/26 (DT-18 §8): the records build «count:vehicle/trailer, country»; a legacy saved text becomes records', function (): void {
    $s = completeDraftState();
    $s = (new GraphEdits())->edit($s, '18', null, '944AKU11/994AQQ11');
    $arrival = array_values(array_filter($s['draft']['transports'], fn(array $row): bool => $row['stage'] === 'arrival'))[0];
    same('944AKU11/994AQQ11', $arrival['registration']);
    same('2:944AKU11/994AQQ11, KZ', $s['draft']['graphTexts']['graph/18/_']['value']);
    $s['draft']['graphTexts']['graph/18/_'] = ['value' => '2:111AAA01/222BBB01, KG', 'status' => 'manual', 'evidenceIds' => [], 'error' => null];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    $arrival = array_values(array_filter($s['draft']['transports'], fn(array $row): bool => $row['stage'] === 'arrival'))[0];
    same(['111AAA01/222BBB01', 'KG'], [$arrival['registration'], $arrival['country']]);
    same([], vehicleErrors($s));
    $s['draft']['graphTexts']['graph/18/_']['value'] = '3:111AAA01/222BBB01, KG';
    $s['draft']['graphTexts']['graph/18/_']['error'] = 'x';
    same(['graph/18/_|VAL-18-01'], vehicleErrors($s));
});

test('graph 21/25 (DT-21 RULE-21-01): «Нет» by default without a transit declaration; after a transit only the vehicle count', function (): void {
    $s = completeDraftState();
    $s['draft'] = Facts::apply($s['draft']);
    same(['value' => 'no', 'source' => 'default'], array_intersect_key($s['draft']['facts']['transit'], ['value' => 1, 'source' => 1]));
    $s['draft']['documents'][] = ['id' => 'doc-transit', ...(new Draft(new Registry()))->row('document'), 'kind' => '09013'];
    $s['draft'] = Facts::apply($s['draft']);
    same(null, $s['draft']['facts']['transit'] ?? null);
    same(true, in_array('transit', array_column(Facts::questions($s['draft']), 'key'), true));
    $s = Facts::set($s, 'transit', 'yes', false);
    errorCode('GRAPH_FORMAT', fn() => (new GraphEdits())->edit($s, '21', null, '944AKU11'));
    $s = (new GraphEdits())->edit($s, '21', null, '1');
    same('1', $s['draft']['graphTexts']['graph/21/_']['value']);
    same([], vehicleErrors($s));
    $s['draft']['graphTexts']['graph/21/_']['value'] = '1:944AKU11, KZ';
    same(['graph/21/_|VAL-21-01'], vehicleErrors($s));
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => (new Customs\Export\XmlProfiles())->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]));
});

function vehicleErrors(array $state): array
{
    return array_values(array_map(fn(array $e): string => $e['address'].'|'.$e['rule'], array_filter((new Customs\Domain\ReviewValidator())->validate($state)['errors'], fn(array $e): bool => in_array($e['code'], ['VEHICLE_COUNT', 'TRANSIT_SHORT'], true))));
}

test('graph 19 (DT-19 VAL-19-01): containers listed while the answer is not «в контейнере»', function (): void {
    $s = completeDraftState();
    $s['draft']['facts']['container'] = ['value' => 'no', 'source' => 'user', 'evidenceIds' => []];
    $rule = fn(array $state): array => array_values(array_map(fn(array $e): string => $e['address'].'|'.$e['rule'], array_filter((new Customs\Domain\ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['code'] === 'CONTAINER_EXCLUDED')));
    same([], $rule($s));
    $s['draft']['containers'] = [['id' => 'container-1', 'number' => 'MSKU1234565', 'lengthCode' => '4', 'sizeCode' => '5', 'typeCode' => 'G1']];
    same(['graph/19/_|VAL-19-01'], $rule($s));
});

test('graph 30 (DT-30 §2, §8): the requisite follows the kind of place; 52 takes the vehicles of graph 18; VAL-30-01', function (): void {
    $s = completeDraftState();
    $set = function (array $state, array $values): array { foreach ($values as $key => $value) $state = (new Draft(new Registry()))->edit($state, 'declaration.'.$key, null, $value); $state['draft'] = GraphDefaults::apply($state['draft']); return $state; };
    $text = fn(array $state): ?string => Customs\Domain\CompactGraphs::locationText($state['draft']['declaration']);
    $rules = fn(array $state): array => array_values(array_unique(array_map(fn(array $e): string => $e['rule'] ?? '-', array_filter((new Customs\Domain\ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === '30'))));
    $s = $set($s, ['locationCode' => '11', 'locationOfficeCode' => '55301', 'locationRegistration' => 'KZ07VSY00000532', 'locationAddress' => null]);
    same('11, 55301, KZ07VSY00000532', $text($s));
    same([], $rules($s));
    $s = $set($s, ['locationRegistration' => null]);
    same(['VAL-30-01'], $rules($s));
    $s = $set($s, ['locationCode' => '99', 'locationAddress' => 'г. Алматы, ул. Складская, 1']);
    same('99, 55301, г. Алматы, ул. Складская, 1', $text($s));
    same([], $rules($s));
    $s = (new GraphEdits())->edit($s, '18', null, '944AKU11/994AQQ11');
    foreach (['locationTransportMode', 'locationVehicles'] as $key) { $s['draft']['declaration'][$key] = null; unset($s['draft']['fieldStates']['declaration/_/'.$key]); }
    $s = $set($s, ['locationCode' => '52']);
    same(['31', '944AKU11;994AQQ11'], [$s['draft']['declaration']['locationTransportMode'], $s['draft']['declaration']['locationVehicles']]);
    same('52, 55301, 31:944AKU11;994AQQ11', $text($s));
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => (new Customs\Export\XmlProfiles())->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]));
});
