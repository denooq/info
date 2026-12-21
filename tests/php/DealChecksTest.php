<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\ReviewValidator;

// Checks of the deal and value graphs (dt40-prod-conformance 7.7): DT-20, DT-22-23, DT-24, DT-54, DT-DTS, DT-Expenses.
function dealRules(array $state, ?string $rule = null): array
{
    $errors = array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => isset($e['rule']) && ($rule === null || $e['rule'] === $rule));
    return array_values(array_map(fn(array $e): string => $e['rule'].'|'.$e['address'].'|'.$e['severity'], $errors));
}

test('the complete draft has none of the deal checks', function (): void {
    $s = completeDraftState();
    foreach (['VAL-20-01', 'VAL-22-01', 'VAL-22-03', 'VAL-22-04', 'VAL-24-01', 'VAL-54-01', 'VAL-DTS-01', 'VAL-DTS-03', 'VAL-Expenses-01'] as $rule) same([], dealRules($s, $rule), $rule);
});

test('EX-20-02, VAL-20-01: the agreed place of delivery is required with the basis', function (): void {
    $s = completeDraftState(); $s['draft']['declaration']['deliveryPlace'] = null;
    same(['VAL-20-01|graph/20/_|warning'], dealRules($s, 'VAL-20-01'));
});

test('EX-22-02, VAL-22-01: the invoice total is the rounded sum of graph 42 (a rule value), and a rate on another date is invalid', function (): void {
    $s = completeDraftState();
    $sum = ReviewValidator::sum(array_column($s['draft']['goods'], 'invoiceValue'));
    // A changed total is recalculated from graph 42 before the checks, so the sum part of VAL-22-01 stays defensive.
    $s['draft']['declaration']['invoiceTotal'] = (string)$sum->plus('1')->toScale(2);
    same([], dealRules($s, 'VAL-22-01'));
    $s['draft']['declaration']['invoiceCurrency'] = 'USD';
    $s['draft']['rates'] = [['id' => 'rate-1', 'currency' => 'USD', 'date' => '2000-01-01', 'value' => '500', 'nominal' => '1']];
    same(true, in_array('VAL-22-01|graph/23/_|blocking', dealRules($s, 'VAL-22-01'), true));
});

test('VAL-22-03 and VAL-22-04 are warnings with both values from the documents', function (): void {
    $s = completeDraftState();
    $currency = $s['draft']['declaration']['invoiceCurrency']; $total = $s['draft']['declaration']['invoiceTotal'];
    $s['evidence']['ev-inv'] = ['documentName' => 'invoice.pdf'];
    $s['candidates'][] = ['address' => 'declaration/_/invoiceCurrency', 'valid' => true, 'value' => $currency === 'EUR' ? 'USD' : 'EUR', 'evidenceIds' => ['ev-inv']];
    $s['sourceValues']['declaration/_/invoiceTotal'] = [['document' => 'invoice.pdf', 'value' => '1.00']];
    $errors = array_values(array_filter((new ReviewValidator())->validate($s)['errors'], fn($e) => in_array($e['rule'] ?? '', ['VAL-22-03', 'VAL-22-04'], true)));
    same(['VAL-22-04', 'VAL-22-03'], array_column($errors, 'rule'));
    same(['warning', 'warning'], array_column($errors, 'severity'));
    truth(str_contains($errors[1]['message'], '1.00') && str_contains($errors[1]['message'], (string)$total));
});

test('EX-24-02, VAL-24-01: both codes of the deal follow the classifier format', function (): void {
    $s = completeDraftState(); $s['draft']['declaration']['transactionCode'] = '10'; $s['draft']['declaration']['transactionFeature'] = '0A';
    same(['VAL-24-01|declaration/_/transactionCode|warning', 'VAL-24-01|declaration/_/transactionFeature|warning'], array_values(array_unique(dealRules($s, 'VAL-24-01'))));
});

test('EX-54-02, VAL-54-01: an expired authority and a place that is only the country', function (): void {
    $s = completeDraftState();
    $s['draft']['declaration']['authorityRequired'] = true; $s['draft']['declaration']['authorityNumber'] = '7';
    $s['draft']['declaration']['authorityDate'] = '2025-01-01'; $s['draft']['declaration']['authorityValidUntil'] = '2025-12-31';
    $s['draft']['declaration']['signatoryPlace'] = 'Республика Казахстан';
    same(['VAL-54-01|declaration/_/authorityValidUntil|warning', 'VAL-54-01|declaration/_/signatoryPlace|warning'], dealRules($s, 'VAL-54-01'));
    $s['draft']['declaration']['authorityValidUntil'] = '2099-12-31'; $s['draft']['declaration']['signatoryPlace'] = 'Алматы';
    same([], dealRules($s, 'VAL-54-01'));
});

test('EX-DTS-02, VAL-DTS-01: methods 2-6 need the form DTS-2 that this version does not fill; VAL-DTS-03 asks 7б and 7в', function (): void {
    $s = completeDraftState(); $s['draft']['goods'][0]['valuationMethod'] = '6';
    same(['VAL-DTS-01|goods/goods-1/valuationMethod|blocking'], dealRules($s, 'VAL-DTS-01'));
    $s = completeDraftState(); $s['draft']['declaration']['dtsRelatedParties'] = true;
    $s['draft']['declaration']['dtsRelationInfluence'] = null; $s['draft']['declaration']['dtsCloseToTestValue'] = null;
    same(['VAL-DTS-03|declaration/_/dtsRelationInfluence|blocking', 'VAL-DTS-03|declaration/_/dtsCloseToTestValue|blocking'], dealRules($s, 'VAL-DTS-03'));
});

test('EX-Expenses-02, VAL-Expenses-01: a cost counted twice and a manual allocation that does not add up', function (): void {
    $s = completeDraftState();
    $cost = ['id' => 'cost-1', 'kind' => 'transport', 'direction' => 'addition', 'amount' => '100.00', 'currency' => 'USD', 'includedInPrice' => false, 'basis' => 'CMR 1', 'evidenceIds' => [], 'allocationBasis' => 'manual', 'allocationConfirmed' => true, 'goodsIds' => ['goods-1'], 'allocations' => ['goods-1' => '100.00']];
    $s['draft']['costs'] = [$cost];
    same([], dealRules($s, 'VAL-Expenses-01'));
    $s['draft']['costs'][] = ['id' => 'cost-2'] + $cost;
    same(['VAL-Expenses-01|cost/cost-2/amount|blocking'], dealRules($s, 'VAL-Expenses-01'));
    $s['draft']['costs'] = [['allocations' => ['goods-1' => '60.00']] + $cost];
    same(['VAL-Expenses-01|cost/cost-1/allocationBasis|blocking'], dealRules($s, 'VAL-Expenses-01'));
});
