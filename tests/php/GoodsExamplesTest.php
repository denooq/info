<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\ReviewValidator;

// Closing of group 6 (task 6.12): the print-control examples of the goods cards (KZ01) and their negative examples.
function goodsExample(): array
{
    $s = completeDraftState();
    $s['draft']['goods'][0] = array_replace($s['draft']['goods'][0], ['description' => 'ЭТИЛАЦЕТАТ', 'packageQuantity' => 136, 'grossMass' => '27860', 'netMass' => '24480',
        'invoiceValue' => '37454.40', 'preferenceFee' => 'ОО', 'preferenceDuty' => 'ОО', 'preferenceExcise' => 'Z', 'preferenceVat' => 'ОО']);
    $s['draft']['declaration']['packageCount'] = 136;
    return $s;
}

function exampleRules(array $state, string $graphId): array
{
    return array_values(array_map(fn(array $e): string => $e['rule'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === $graphId && isset($e['rule']))));
}

test('EX-31-01, 33-01, 34-01, 35-01, 36-01, 37-01, 39-01, 40-01, 42-01, 43-01: goods graphs as printed', function (): void {
    $s = goodsExample();
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $g = (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$calculation, 'consistent' => true]])['goods'][0];
    same(true, str_starts_with($g['description'], '1. ЭТИЛАЦЕТАТ'));
    $items = []; foreach ((new CompactGraphs())->project($s) as $item) if ($item['entityId'] === 'goods-1') $items[$item['graphId']] = $item;
    same(true, str_contains((string) $items['31']['value'], '136'));
    same(['2915310000', ''], [$g['commodityCode'], (string) ($items['41']['value'] ?? '')]);
    same('CN', $g['origin']);
    same(['27860,000', '24480,000'], [$g['grossMass'], $g['netMass']]);
    same('ООООZОО', $g['preference']);
    same('4000 000', $items['37']['value']);
    same(['', ''], [$g['quota'], $g['previousDocuments']]);
    same(true, str_contains($g['invoiceValue'], '37454'));
    same('1', $g['mos']);
});

test('EX-33-02, 34-02, 35-02, 36-02, 37-02, 39-02, 42-02, 43-02: negative goods examples give their errors', function (): void {
    $case = function (callable $change, string $graphId, string $rule): void { $s = goodsExample(); $change($s); same(true, in_array($rule, exampleRules($s, $graphId), true), $rule); };
    $case(function (array &$s) { $s['draft']['goods'][0]['commodityCode'] = '9999999999'; }, '33', 'VAL-33-01');
    $case(function (array &$s) { $s['draft']['goods'][0]['preferenceDuty'] = 'РП'; }, '34', 'VAL-34-01');
    $case(function (array &$s) { $s['draft']['goods'][0]['grossMass'] = '20000'; }, '35', 'VAL-35-01');
    $case(function (array &$s) { $s['draft']['goods'][0]['preferenceFee'] = 'XX'; $s['draft']['fieldStates']['goods/goods-1/preferenceFee'] = ['status' => 'auto', 'candidateId' => null, 'evidenceIds' => []]; }, '36', 'VAL-36-01');
    $case(function (array &$s) { $s['draft']['goods'][0]['previousProcedure'] = '80'; }, '37', 'VAL-37-01');
    $case(function (array &$s) { foreach (['hasQuota' => true, 'quotaRemainder' => '100', 'quotaUnit' => '166', 'quotaWriteOff' => '200'] as $k => $v) $s['draft']['goods'][0][$k] = $v; $s['draft']['facts']['quota:goods-1'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []]; }, '39', 'VAL-39-01');
    $case(function (array &$s) { $s['draft']['goods'][0]['invoiceValue'] = '-5'; }, '42', 'VAL-42-01');
    $case(function (array &$s) { $s['draft']['goods'][0]['valuationMethod'] = '7'; }, '43', 'VAL-43-01');
});

test('EX-40-02: a transit declaration 09013 in the set leaves graph 40 empty; its number stays in graph 44', function (): void {
    $s = goodsExample();
    $s['draft']['documents'][] = ['id' => 'doc-transit', 'kind' => '09013', 'number' => '50401/011226/0001234', 'date' => '2026-12-01', 'goodsIds' => ['goods-1'], 'documentIds' => []];
    $items = []; foreach ((new CompactGraphs())->project($s) as $item) if ($item['entityId'] === 'goods-1') $items[$item['graphId']] = $item;
    same(null, $items['40']['value']);
    same(true, str_contains((string) $items['44']['value'], '50401/011226/0001234'));
});
