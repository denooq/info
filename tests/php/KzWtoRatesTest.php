<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Facts;
use Customs\Domain\GraphDefaults;
use Customs\Domain\StatutoryRules;
use Customs\Domain\TariffCatalogue;

/** A complete draft whose goods have the given TN VED codes, with the rates applied. */
function wtoState(array $codes, ?string $answer = null): array
{
    $s = completeDraftState(count($codes));
    foreach ($codes as $i => $code) {
        $s['draft']['goods'][$i]['commodityCode'] = $code;
        // As after recognition: the duty feature follows the rate (graph 36, RULE-36-01).
        $s['draft']['fieldStates']['goods/goods-' . ($i + 1) . '/preferenceDuty']['status'] = 'profile';
    }
    if ($answer !== null) $s['draft']['facts']['wto'] = ['value' => $answer, 'source' => 'user', 'evidenceIds' => []];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    return (new StatutoryRules())->apply($s);
}

test('RK WTO list (EEC Council decision 59, edition 01.11.2026): rates of the filed DTs and the date footnotes', function (): void {
    $catalogue = new TariffCatalogue();
    same('0', $catalogue->wto('8483608000', '2026-11-20')['rule']['percent']);
    same('10', $catalogue->wto('8505199000', '2026-11-20')['rule']['percent']);
    same('8', $catalogue->wto('4016999708', '2026-11-20')['rule']['percent']);
    same(null, $catalogue->wto('2915310000', '2026-11-20'));
    // «Ставка применяется с 01.01.2030» (footnote 8): not yet; «ставка ЕТТ применяется с 01.03.2023» (10): no more.
    same(null, $catalogue->wto('8536508002', '2026-11-20'));
    same('0', $catalogue->wto('8536508002', '2030-01-01')['rule']['percent']);
    same(null, $catalogue->wto('7606122003', '2026-11-20'));
    same('10', $catalogue->wto('7606122003', '2023-02-28')['rule']['percent']);
    // «X, но не менее Y евро за 1 кг» is the combined rule; a rate the calculation does not support has no rule.
    same(['operator' => 'max', 'operands' => [['kind' => 'ad_valorem', 'percent' => '15', 'basis' => 'customs_value'], ['kind' => 'specific', 'amount' => '0.15', 'currency' => 'EUR', 'per_quantity' => '1', 'unit_symbol' => 'кг', 'unit_code' => '166', 'quantity_basis' => 'net_mass']]], $catalogue->wto('0206210000', '2026-11-20')['rule']);
    same(null, $catalogue->wto('2205101000', '2026-11-20')['rule']);
});

test('the «Опросник» tab asks for the RK WTO rates only when goods are in the list; ETT by default, one rate type for the DT', function (): void {
    $s = wtoState(['2915310000']);
    same(false, isset(Facts::active($s['draft'])['wto']));
    same('ETT', $s['draft']['keden']['rateType']);
    $s = wtoState(['2915310000', '8505199000']);
    same(['value' => 'no', 'source' => 'default', 'evidenceIds' => []], $s['draft']['facts']['wto']);
    same([], Facts::tabUnanswered($s['draft']));
    $question = array_values(array_filter(Facts::questions($s['draft']), fn(array $q): bool => $q['key'] === 'wto'))[0];
    truth(str_ends_with($question['question'], 'В перечне ВТО товары № 2.'), $question['question']);
    // ETT: the item keeps its ETT rate.
    same('ETT', $s['draft']['keden']['rateType']);
    truth($s['draft']['goods'][1]['dutyRate'] !== '10' || $s['draft']['goods'][1]['_tariff']['wto'] === null);
    same(null, $s['draft']['goods'][1]['_tariff']['wto']);
});

test('the declarant chose the RK WTO rates: the listed items take the reduced rate with the list as evidence, the others stay ETT', function (): void {
    $s = wtoState(['2915310000', '8483608000', '8505199000'], 'yes');
    same('WTO', $s['draft']['keden']['rateType']);
    same(['advalorem', '0'], [$s['draft']['goods'][1]['dutyFormula'], $s['draft']['goods'][1]['dutyRate']]);
    same('ZZ', $s['draft']['goods'][1]['preferenceDuty']);
    same(['advalorem', '10'], [$s['draft']['goods'][2]['dutyFormula'], $s['draft']['goods'][2]['dutyRate']]);
    $evidence = $s['draft']['fieldStates']['goods/goods-3/dutyRate']['evidenceIds'][0];
    truth(str_starts_with($evidence, 'tariff-wto-8505199000-'), $evidence);
    truth(str_contains($s['evidence'][$evidence]['quote'], '№ 59'), $s['evidence'][$evidence]['quote']);
    same(null, $s['draft']['goods'][0]['_tariff']['wto']);
    same('resolved', $s['draft']['statutoryRules']['goods']['goods-3']['status']);
    // Keden XML: RateType of the DT.
    // Graph 41 of 8483608000 is pieces.
    foreach ($s['draft']['goods'] as $i => $goods) if ($goods['additionalUnitRequired'] === true) $s['draft']['goods'][$i]['additionalQuantity'] = '10';
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Customs\Domain\Calculator())->calculate($s);
    $snapshot = (new Customs\Export\Snapshot())->confirm($s, $s['calculation']['hash'])['confirmed'];
    truth(str_contains((new Customs\Export\XmlProfiles())->serialize($snapshot)['declaration.xml'], '<ccecd:RateType>WTO</ccecd:RateType>'));
    // Back to ETT: the reduced rate goes away.
    $s['draft']['facts']['wto'] = ['value' => 'no', 'source' => 'user', 'evidenceIds' => []];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    $s = (new StatutoryRules())->apply($s);
    same('ETT', $s['draft']['keden']['rateType']);
    same(null, $s['draft']['goods'][2]['_tariff']['wto']);
});

test('an RK WTO rate the calculation does not support leaves the duty empty and blocks the calculation, never the ETT rate', function (): void {
    $s = wtoState(['2205101000'], 'yes');
    same(null, $s['draft']['goods'][0]['dutyRate']);
    same('unsupported', $s['draft']['statutoryRules']['goods']['goods-1']['status']);
    truth(str_contains($s['draft']['statutoryRules']['goods']['goods-1']['message'], 'Ставка ВТО РК'));
});
