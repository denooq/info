<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\Facts;
use Customs\Domain\ReviewValidator;

// Goods graphs 37, 39 and 40 by section 8 of the prod cards, and the rules of the goods checks (DT-31…43 §5).
function goodsItem(array $state, string $graphId): array
{
    foreach ((new CompactGraphs())->project($state) as $item) if ($item['graphId'] === $graphId && $item['entityId'] === 'goods-1') return $item;
    throw new RuntimeException('No graph '.$graphId);
}

function goodsRules(array $state, ?string $graphId = null): array
{
    return array_values(array_map(fn(array $e): string => $e['rule'].'|'.$e['severity'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => isset($e['rule']) && ($graphId === null || $e['graphId'] === $graphId))));
}

function goodsPrint(array $state): array
{
    $state['confirmed'] = $state['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($state);
    return (new Customs\Export\DeclarationPrint())->model([...$state, 'calculation' => [...$calculation, 'consistent' => true]])['goods'][0];
}

test('EX-37: graph 37 reads «current+previous» and the movement feature after a space', function (): void {
    same('4000 000', goodsItem(completeDraftState(), '37')['value']);
});

test('EX-39 / VAL-39-01: the quota opens remainder, unit and write-off; «Нет» clears them; write-off above the remainder is an error', function (): void {
    $s = completeDraftState();
    same(null, goodsItem($s, '39')['value']);
    same('', goodsPrint($s)['quota']);
    $s = Facts::set($s, 'quota:goods-1', 'yes', false); $s['draft'] = Facts::apply($s['draft']);
    same(true, $s['draft']['goods'][0]['hasQuota']);
    same(['goods.hasQuota', 'goods.quotaRemainder', 'goods.quotaUnit', 'goods.quotaWriteOff'], array_column(goodsItem($s, '39')['inputs'], 'fieldId'));
    foreach (['quotaRemainder' => '10000', 'quotaUnit' => '113', 'quotaWriteOff' => '4000'] as $key => $value) $s['draft']['goods'][0][$key] = $value;
    same(true, (bool) preg_match('~^10000 \S+/4000$~u', (string) goodsItem($s, '39')['value']));
    same(goodsItem($s, '39')['value'], goodsPrint($s)['quota']);
    same([], goodsRules($s, '39'));
    $s['draft']['goods'][0]['quotaWriteOff'] = '12000';
    same(['VAL-39-01|blocking'], goodsRules($s, '39'));
    $s = Facts::set($s, 'quota:goods-1', 'no', true); $s['draft'] = Facts::apply($s['draft']);
    same([null, null, null], [$s['draft']['goods'][0]['quotaRemainder'], $s['draft']['goods'][0]['quotaUnit'], $s['draft']['goods'][0]['quotaWriteOff']]);
});

test('EX-40 / RULE-40-01: previous procedure 00 leaves graph 40 empty; 78 needs «number/item» records, printed with «; »', function (): void {
    $s = completeDraftState();
    same('00', $s['draft']['goods'][0]['previousProcedure']);
    same(null, goodsItem($s, '40')['value']);
    same([], array_values(array_filter((new ReviewValidator())->validate($s)['errors'], fn(array $e): bool => $e['graphId'] === '40')));
    $s['draft']['goods'][0]['previousProcedure'] = '78';
    same(['REQUIRED'], array_column(array_values(array_filter((new ReviewValidator())->validate($s)['errors'], fn(array $e): bool => $e['graphId'] === '40')), 'code'));
    $s['draft']['goods'][0]['previousDocuments'] = ['50401/010126/0012345/3', '50401/020126/0000077/'];
    same(['VALUE'], array_column(array_values(array_filter((new ReviewValidator())->validate($s)['errors'], fn(array $e): bool => $e['graphId'] === '40')), 'code'));
    $s['draft']['goods'][0]['previousDocuments'] = ['50401/010126/0012345/3', '50401/020126/0000077/1'];
    same([], array_values(array_filter((new ReviewValidator())->validate($s)['errors'], fn(array $e): bool => $e['graphId'] === '40')));
    same('50401/010126/0012345/3; 50401/020126/0000077/1', goodsItem($s, '40')['value']);
    same('50401/010126/0012345/3; 50401/020126/0000077/1', goodsPrint($s)['previousDocuments']);
});

test('EX-31-02 (cannot arise), VAL-31-03, 31-04, 31-05, 31-06, 31-07, 31-08: the graph 31 checks carry the prod rules; VAL-31-01 cannot arise', function (): void {
    $s = completeDraftState(2);
    same([], goodsRules($s, '31'));
    // VAL-31-01: «Без упаковки» excludes the kinds in the form and the defaults keep one of them, so the conflict never reaches the check.
    $s['draft']['goods'][0]['noPackage'] = true; $s['draft']['goods'][0]['packageKinds'] = ['package'];
    same(false, in_array('VAL-31-01|blocking', goodsRules($s, '31'), true));
    $s['draft']['goods'][0]['noPackage'] = false; $s['draft']['goods'][0]['packageKinds'] = [];
    $s['draft']['fieldStates']['goods/goods-1/packageKinds'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => []];
    same(['VAL-31-03|blocking'], goodsRules($s, '31'));
    $s['draft']['goods'][0]['packageKinds'] = ['tara'];
    same(['VAL-31-04|blocking'], goodsRules($s, '31'));
    $s = completeDraftState(2);
    $s['draft']['declaration']['containerNumbers'] = ['MSKU1234565', 'TGHU7654321']; $s['draft']['goods'][0]['containerNumbers'] = ['ABCU0000000'];
    $rules = goodsRules($s, '31');
    same(true, in_array('VAL-31-05|blocking', $rules, true) && in_array('VAL-31-06|warning', $rules, true));
    $s = completeDraftState(2);
    $s['draft']['goods'][1]['sourceLineIds'] = $s['draft']['goods'][0]['sourceLineIds'];
    same(['VAL-31-07|blocking'], goodsRules($s, '31'));
    $s['draft']['goods'] = [];
    same(true, in_array('VAL-31-08|blocking', goodsRules($s, '31'), true));
});

test('VAL-33-01, 36-01, 36-03, 42-01, 43-01: the goods code, preference, price and method checks carry the prod rules', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['commodityCode'] = '9999999999';
    same(true, in_array('VAL-33-01|blocking', goodsRules($s, '33'), true));
    $s = completeDraftState();
    // A code typed by hand outside the incomplete preference list is allowed; one from the documents is checked.
    $s['draft']['goods'][0]['preferenceVat'] = 'XX'; $s['draft']['fieldStates']['goods/goods-1/preferenceVat'] = ['status' => 'auto', 'candidateId' => null, 'evidenceIds' => []];
    same(true, in_array('VAL-36-01|blocking', goodsRules($s, '36'), true));
    $s = completeDraftState();
    $s['draft']['documents'][] = ['id' => 'doc-origin', 'kind' => '06011', 'number' => 'CT-1 1', 'date' => '2026-12-01', 'goodsIds' => ['goods-1'], 'documentIds' => []];
    same(true, in_array('VAL-36-03|warning', goodsRules($s, '36'), true));
    $s = completeDraftState();
    $s['draft']['goods'][0]['invoiceValue'] = '-1';
    same(true, in_array('VAL-42-01|blocking', goodsRules($s, '42'), true));
    $s = completeDraftState();
    $s['draft']['goods'][0]['valuationMethod'] = '9';
    same(true, in_array('VAL-43-01|blocking', goodsRules($s, '43'), true));
});
