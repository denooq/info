<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\Facts;
use Customs\Domain\GraphProjection;
use Customs\Domain\ReviewValidator;

// Graph 48 (DT-B-48): the deferral or instalment by the fact `delay` and the decision of graph 44.
function deferralErrors(array $state): array
{
    return array_values(array_map(fn(array $e): string => ($e['rule'] ?? $e['code']).'|'.$e['address'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === '48')));
}

function deferralState(string $delay): array
{
    $s = completeDraftState();
    $s['draft']['facts']['delay'] = ['value' => $delay, 'source' => 'user', 'evidenceIds' => []];
    $s['draft']['declaration']['deferredPaymentCode'] = null; $s['draft']['declaration']['deferredDeadlines'] = [];
    $s['draft'] = Facts::apply($s['draft']);
    return $s;
}

test('without a deferral graph 48 does not apply and has no checks', function (): void {
    $s = deferralState('no');
    same(false, $s['draft']['declaration']['deferment']);
    same([], deferralErrors($s));
    same(null, (new CompactGraphs())->item($s, '48', null)['value']);
    $graphs = array_column((new GraphProjection())->project($s)['graphs'], null, 'id');
    same('not_applicable', $graphs['48']['status']);
});

test('EX-B-02, VAL-B-01: a VAT deferral needs the kind, the deadlines and the decision 07022 in graph 44', function (): void {
    $s = deferralState('deferral');
    same(true, $s['draft']['declaration']['deferment']);
    $errors = deferralErrors($s);
    same(true, in_array('VAL-B-01|graph/48/_', $errors, true));
    foreach (['deferredPaymentCode', 'deferredDeadlines'] as $key) same(true, (bool)array_filter($errors, fn($e) => str_ends_with($e, 'declaration/_/'.$key)), $key);

    $s['draft']['declaration']['deferredPaymentCode'] = '5010';
    $s['draft']['declaration']['deferredDeadlines'] = ['2027-03-15', '2027-06-15'];
    $s['draft']['documents'][] = ['id' => 'doc-deferral', 'kind' => '07022', 'number' => '12-34/567', 'date' => '2026-12-10', 'goodsIds' => [], 'documentIds' => []];
    same([], deferralErrors($s));
    same('5010-15.03.2027; 5010-15.06.2027', (new CompactGraphs())->item($s, '48', null)['value']);
});

test('the decision on a customs duty deferral 07021 also satisfies VAL-B-01; an instalment is a deferment too', function (): void {
    $s = deferralState('installment');
    $s['draft']['declaration']['deferredPaymentCode'] = '1010';
    $s['draft']['declaration']['deferredDeadlines'] = ['2027-02-01'];
    same(['VAL-B-01|graph/48/_'], deferralErrors($s));
    $s['draft']['documents'][] = ['id' => 'doc-deferral', 'kind' => '07021', 'number' => '1', 'date' => '2026-12-10', 'goodsIds' => [], 'documentIds' => []];
    same([], deferralErrors($s));
});
