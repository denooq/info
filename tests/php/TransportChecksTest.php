<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\ReviewValidator;

// Checks of the «Перевозка» tab with the rule of the prod cards (DT-06, DT-15, DT-17 §5): one case per rule.
function transportRules(array $state, string $graphId): array
{
    return array_values(array_map(fn(array $e): string => ($e['rule'] ?? '-').'|'.$e['severity'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === $graphId && isset($e['rule']))));
}

test('VAL-15-03 / VAL-15-04: graph 15 without a country, then with a code outside the dictionary', function (): void {
    $s = completeDraftState();
    same([], transportRules($s, '15'));
    $s['draft']['declaration']['dispatchCountry'] = null;
    same(['VAL-15-03|warning'], transportRules($s, '15'));
    $s['draft']['declaration']['dispatchCountry'] = 'XX';
    same(['VAL-15-04|warning'], transportRules($s, '15'));
});

test('VAL-17-03: the CMR names another destination country than graph 17', function (): void {
    $s = completeDraftState();
    $s['draft']['declaration']['destinationCountry'] = 'UZ';
    $s['draft']['fieldStates']['declaration/_/destinationCountry'] = ['status' => 'auto', 'candidateId' => 'c', 'evidenceIds' => ['e'], 'conflict' => false, 'needsReview' => false];
    $s['evidence']['e'] = ['documentName' => '02015-CMR.pdf', 'quote' => 'Страна назначения: Узбекистан'];
    $s['candidates']['c'] = ['id' => 'c', 'address' => 'declaration/_/destinationCountry', 'value' => 'UZ', 'valid' => true, 'evidenceIds' => ['e']];
    same(['VAL-17-03|warning'], transportRules($s, '17'));
});

test('VAL-06-01 / VAL-06-03 / VAL-06-04: graph 6 against the goods places, another document and empty', function (): void {
    $s = completeDraftState(2);
    $s['draft']['declaration']['packageCount'] = 10; $s['draft']['goods'][0]['packageQuantity'] = 6; $s['draft']['goods'][1]['packageQuantity'] = 5;
    same(['VAL-06-01|warning'], transportRules($s, '6'));
    $s['draft']['goods'][1]['packageQuantity'] = 4;
    $s['evidence']['e1'] = ['documentName' => '04131-упаковочный.pdf', 'quote' => 'Total 500 cartons'];
    $s['candidates']['c1'] = ['id' => 'c1', 'address' => 'declaration/_/packageCount', 'value' => 500, 'valid' => true, 'evidenceIds' => ['e1']];
    same(['VAL-06-03|warning'], transportRules($s, '6'));
    unset($s['candidates']['c1']); $s['draft']['declaration']['packageCount'] = null;
    same(['VAL-06-04|blocking'], transportRules($s, '6'));
});
