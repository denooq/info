<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Normalizer;
use Customs\Domain\Registry;
use Customs\Domain\TariffCatalogue;

function referenceCatalog(string $file): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/reference/source-documents/ДТ40/' . $file), true, 512, JSON_THROW_ON_ERROR);
}

test('catalogs come from the user DT40 reference files', function (): void {
    $lists = Registry::resource('catalogs')['lists'];
    same(249, count($lists['countries']));
    same(array_column(referenceCatalog('countries_eaeu.json'), 'code'), array_column($lists['countries'], 'code'));
    same(92, count($lists['customsOffices']));
    same(12, count($lists['goodsLocations']));
    same(17, count($lists['deliveryTerms']));
    same(12, count($lists['transportModes']));
    same(26, count($lists['nomenclatureUnits']));
    same(26, count($lists['units']));
    same(44, count($lists['payments']));
    same('goodsLocations', Registry::resource('catalogs')['fieldCatalogs']['declaration.locationCode']);
});

test('customs offices are coded by the national code and searchable by the full code and name', function (): void {
    $offices = array_column(Registry::resource('catalogs')['lists']['customsOffices'], null, 'code');
    same('39855301', $offices['55301']['fullCode']);
    truth(str_contains($offices['55301']['label'], 'ЖЕТІСУ') && str_contains($offices['55301']['label'], '39855301'), $offices['55301']['label']);
    $found = array_values(array_filter($offices, static fn(array $row): bool => str_contains(mb_strtolower($row['label']), mb_strtolower('Жетісу'))));
    same(['55301'], array_column($found, 'code'));
    same([], (new Normalizer())->issues((new Registry())->field('declaration.borderOfficeCode'), '55301'));
});

test('aliases of the old lists survive the switch to reference files', function (): void {
    $value = fn(string $field, string $raw) => (new Normalizer())->value((new Registry())->field($field), $raw, null, '');
    same('166', $value('goods.quotaUnit', 'kg'));
    same('40', $value('transport.mode', 'AIR'));
    same('EXW', $value('declaration.deliveryCode', 'EX WORKS'));
    same('DE', $value('goods.originCountry', 'ГЕРМАНИЯ'));
});

test('special values of graphs 16, 18 and 21 are accepted, unknown codes are not', function (): void {
    $registry = new Registry(); $normalizer = new Normalizer();
    same([], $normalizer->issues($registry->field('transport.country'), '00'));
    same([], $normalizer->issues($registry->field('transport.country'), '99'));
    same([], $normalizer->issues($registry->field('transport.country'), 'KZ'));
    same([], $normalizer->issues($registry->field('declaration.originCountry'), 'РАЗНЫЕ'));
    same([], $normalizer->issues($registry->field('declaration.originCountry'), 'ЕВРОСОЮЗ'));
    truth($normalizer->issues($registry->field('transport.country'), 'XX') !== [], 'XX rejected');
    truth($normalizer->issues($registry->field('goods.originCountry'), '00') !== [], '00 is not an origin country');
});

test('additional units of the tariff catalogue match the user TN VED unit file', function (): void {
    $reference = referenceCatalog('tnved_units_41.json');
    $tariff = new TariffCatalogue();
    same(['796', '006'], $reference['3702319100']);
    same(['796', '006'], $tariff->get('3702319100')['units']['additional_unit_codes']);
    // Codes without an entry in the file need no additional unit.
    same([], $tariff->get('0201100001')['units']['additional_unit_codes']);
    truth(!isset($reference['0201100001']), 'no reference entry');
    foreach (['01', '22', '37', '84', '87'] as $group) {
        $items = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/tnved/tariffs/' . $group . '.json'), true)['items'];
        foreach ($items as $code => $item) same($reference[$code] ?? [], $item['units']['additional_unit_codes']);
    }
});

test('graph 36 preference lists follow appendix 7 for EAEU and Kazakhstan', function (): void {
    $lists = Registry::resource('catalogs')['lists'];
    $codes = fn(string $list) => array_column($lists[$list], 'code');
    foreach (['ОО', 'ZZ', 'ПВ', 'ЭК'] as $code) truth(in_array($code, $codes('preferencesDuty'), true), 'duty ' . $code);
    foreach (['ОО', 'ZZ'] as $code) { truth(in_array($code, $codes('preferencesFee'), true), 'fee ' . $code); truth(in_array($code, $codes('preferencesVat'), true), 'vat ' . $code); }
    foreach (['О', 'Z'] as $code) truth(in_array($code, $codes('preferencesExcise'), true), 'excise ' . $code);
    // Kazakh export duty exemptions (3.2.4) and other member states are out of the catalog.
    truth(!in_array('КП', $codes('preferencesDuty'), true), 'no export duty exemption');
    foreach (['preferencesFee', 'preferencesDuty', 'preferencesExcise', 'preferencesVat'] as $list) foreach ($lists[$list] as $row) {
        truth(preg_match('/^(?:[А-ЯЁ]{1,2}|Z{1,2})$/uD', $row['code']) === 1, $list . ' ' . $row['code']);
        truth(!str_starts_with($row['label'], 'Исключена'), 'excluded position ' . $row['code']);
    }
    same('О', mb_substr('ОО', 0, 1)); truth(in_array('ОО', $codes('preferencesDuty'), true) && !in_array('OO', $codes('preferencesDuty'), true), 'Cyrillic О');
    same('preferencesExcise', Registry::resource('catalogs')['fieldCatalogs']['goods.preferenceExcise']);
});

test('graph 36 defaults to ООООZОО and the old two-letter excise default is migrated', function (): void {
    $state = completeDraftState();
    $id = $state['draft']['goods'][0]['id'];
    foreach (['preferenceFee', 'preferenceDuty', 'preferenceExcise', 'preferenceVat', 'hasPreference'] as $key) { $state['draft']['goods'][0][$key] = null; unset($state['draft']['fieldStates']['goods/' . $id . '/' . $key]); }
    $draft = \Customs\Domain\GraphDefaults::apply($state['draft']);
    same('ООООZОО', implode('', array_map(fn($key) => $draft['goods'][0][$key], ['preferenceFee', 'preferenceDuty', 'preferenceExcise', 'preferenceVat'])));
    same([], array_values(array_filter((new \Customs\Domain\ReviewValidator())->validate($state)['errors'], fn($e) => $e['graphId'] === '36')));
    $draft['goods'][0]['preferenceExcise'] = 'ОО';
    same('Z', \Customs\Domain\GraphDefaults::apply($draft)['goods'][0]['preferenceExcise']);
    $draft['fieldStates']['goods/' . $id . '/preferenceExcise'] = ['status' => 'manual'];
    same('ОО', \Customs\Domain\GraphDefaults::apply($draft)['goods'][0]['preferenceExcise']);
});
