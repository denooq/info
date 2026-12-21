<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Calculator;
use Customs\Domain\GraphDefaults;
use Customs\Domain\ReviewValidator;
use Customs\Export\DeclarationPrint;
use Customs\Http\ApiError;

// dt40-prod-conformance 8.3: VAL-12-01, 47-01, 32-01, 05-01, the active value of omitted graphs, CROSS-01…14 for IM 40.
function calcChecks(array $state): array
{
    return array_values(array_unique(array_map(fn(array $e): string => ($e['rule'] ?? $e['code']).'|'.$e['address'], (new ReviewValidator())->validate($state)['errors'])));
}

function calcError(callable $run): ?ApiError
{
    try { $run(); } catch (ApiError $e) { return $e; }
    return null;
}

test('EX-10-02, 13-02, 27-02, 28-02, 49-02, 50-02, 51-02, 52-02, 53-02; VAL-10-01 … VAL-53-01 and VAL-15-05/17-05: a value left in an omitted graph is a blocking error', function (): void {
    foreach (['10', '13', '27', '28', '49', '50', '51', '52', '53', '15b', '17b'] as $id) {
        $s = completeDraftState();
        $s['draft']['graphTexts']['graph/'.$id.'/_'] = ['value' => 'остаток импорта', 'status' => 'manual', 'evidenceIds' => []];
        $rule = in_array($id, ['15b', '17b'], true) ? 'VAL-'.substr($id, 0, 2).'-05' : 'VAL-'.$id.'-01';
        same([$rule.'|graph/'.$id.'/_'], calcChecks($s), $id);
        same(false, (new ReviewValidator())->validate($s)['valid'], $id);
    }
});

test('EX-05-02, 32-02; VAL-05-01 and VAL-32-01: 1…999 goods items with unique numbers', function (): void {
    $s = completeDraftState(); $s['draft']['goods'][] = $s['draft']['goods'][0];
    same(true, in_array('VAL-32-01|goods', calcChecks($s), true));
    $s = completeDraftState(); $s['draft']['goods'] = [];
    same(true, in_array('VAL-31-08|goods', calcChecks($s), true));
    $s = completeDraftState(); $goods = $s['draft']['goods'][0];
    $s['draft']['goods'] = array_map(fn($i) => ['id' => 'goods-'.$i] + $goods, range(1, 1000));
    same(true, in_array('VAL-05-01|goods', calcChecks($s), true));
});

test('EX-12-02, VAL-12-01: graph 12 is the sum of graphs 45 in the calculation', function (): void {
    $calculation = (new Calculator())->calculate(completeDraftState());
    $sum = Brick\Math\BigDecimal::zero(); foreach ($calculation['items'] as $item) $sum = $sum->plus($item['customsValue']);
    same((string)$sum->toScale(2), $calculation['totals']['customsValue']);
});

test('EX-47-02, VAL-47-01: a duty rate without its base parameter stops the calculation with the prod text', function (): void {
    $s = completeDraftState(); $g = &$s['draft']['goods'][0];
    $g['dutyFormula'] = 'specific'; $g['dutyQuantityBasis'] = 'net_mass'; $g['dutyCurrency'] = 'EUR'; $g['dutyUnitSymbol'] = 'кг'; $g['dutyUnitCode'] = '796'; $g['dutySpecificRate'] = '0.5';
    unset($g);
    $duty = new ReflectionMethod(Calculator::class, 'duty');
    $error = calcError(fn() => $duty->invoke(null, $s['draft']['goods'][0], '1000.00', $s['draft']['rates']));
    same('TARIFF_UNIT', $error?->errorCode);
    same('VAL-47-01', $error->details['rule']);
    truth(str_starts_with($error->getMessage(), 'Проверьте версию тарифа, единицу и основание расчёта'));
});

test('CROSS-01, 04, 05, 07, 09, 13: errors lead to the graph where the user fixes them', function (): void {
    $s = completeDraftState(); $s['draft']['documents'][0]['number'] = null;
    same(['VAL-44-04|document/doc-invoice/number'], calcChecks($s));                                   // CROSS-01
    $s = completeDraftState(); $s['draft']['declaration']['packageCount'] = 999;
    same(true, (bool)array_filter(calcChecks($s), fn($e) => str_starts_with($e, 'VAL-06-0')));          // CROSS-04
    $s = completeDraftState(); $s['draft']['facts']['container'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    $s['draft']['declaration']['containerNumbers'] = [];
    same(true, in_array('CONTAINER_REQUIRED|graph/19/_', calcChecks($s), true));                      // CROSS-05
    $s = completeDraftState(); $s['draft']['goods'][0]['previousProcedure'] = '80';
    same(true, in_array('VAL-37-01|goods/goods-1/previousProcedure', calcChecks($s), true));           // CROSS-07
    $s = completeDraftState(); $s['draft']['declaration']['signatureDate'] = '2026-12-01';
    same(['VAL-22-01|graph/23/_'], calcChecks($s));                                                   // CROSS-09
    $s = completeDraftState(); $s['draft']['declaration']['procedure'] = '10';
    same(true, in_array('VAL-01-01|declaration/_/procedure', calcChecks($s), true));                  // CROSS-13
});

test('CROSS-02, 03, 06, 08: common documents, manual countries, a new TN VED code and graph 22 from graph 42', function (): void {
    $s = completeDraftState();
    $s['draft']['documents'][] = ['id' => 'doc-ct', 'kind' => '06011', 'number' => 'CT-1', 'date' => '2026-12-01', 'goodsIds' => [], 'documentIds' => []];
    truth(ReviewValidator::originProof($s['draft'], 'goods-1'));                                     // CROSS-02
    $s = completeDraftState(); $s['draft']['declaration']['dispatchCountry'] = 'DE';
    $s['draft']['fieldStates']['declaration/_/dispatchCountry'] = ['status' => 'manual', 'evidenceIds' => []];
    same('DE', GraphDefaults::apply($s['draft'])['declaration']['dispatchCountry']);                 // CROSS-03
    $s = completeDraftState(); $description = $s['draft']['goods'][0]['description'];
    $s['draft']['goods'][0]['commodityCode'] = '8471300000';
    same($description, GraphDefaults::apply($s['draft'])['goods'][0]['description']);                // CROSS-06
    $s = completeDraftState(); $s['draft']['declaration']['invoiceTotal'] = '1.00';
    same('37454.40', GraphDefaults::apply($s['draft'])['declaration']['invoiceTotal']);              // CROSS-08
});

test('CROSS-10, 11, 12, 14: method and costs before calculation, paid may differ, stale print, DTS answers', function (): void {
    $s = completeDraftState(); $s['draft']['goods'][0]['valuationMethod'] = '6';
    same(true, in_array('VAL-DTS-01|goods/goods-1/valuationMethod', calcChecks($s), true));          // CROSS-10
    $s = completeDraftState(); $s['draft']['facts']['paid'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    $s['draft']['declaration']['paymentFactsAvailable'] = true;
    $s['draft']['payments'] = [['id' => 'pay-1', 'code' => '1010', 'amount' => '1.00', 'source' => 'bank', 'documentNumber' => '1', 'date' => '2026-12-10']];
    $calculation = (new Calculator())->calculate($s);
    same('1.00', (string)$calculation['actualPaid']['1010']);                                        // CROSS-11: underpaid still calculates
    $s = completeDraftState(); $s['calculation'] = [...(new Calculator())->calculate($s), 'consistent' => true]; $s['dataRevision']++;
    same('CALC_STALE', calcError(fn() => (new DeclarationPrint())->model($s))?->errorCode);           // CROSS-12
    $s = completeDraftState(); $s['draft']['declaration']['dtsRelatedParties'] = true;
    $s['draft']['declaration']['dtsRelationInfluence'] = null;
    same(true, in_array('VAL-DTS-03|declaration/_/dtsRelationInfluence', calcChecks($s), true));       // CROSS-14
});

test('9.2: VAL-20-01 is the missing place with a basis; without a basis graph 20 is only required', function (): void {
    $s = completeDraftState(); $s['draft']['declaration']['deliveryCode'] = null; $s['draft']['declaration']['deliveryPlace'] = null;
    same([], array_values(array_filter(calcChecks($s), fn($e) => str_starts_with($e, 'VAL-20-01'))));
    same(true, in_array('REQUIRED|graph/20/_', calcChecks($s), true));
});
