<?php
declare(strict_types=1);

use Customs\FieldMapping\FieldCatalog;
use Customs\FieldMapping\PrioritySelector;

function selectorTarget(string $graphId, string $field): array
{
    foreach ((new FieldCatalog())->targets() as $target) if ($target['graphId'] === $graphId && $target['field'] === $field) return $target;
    throw new RuntimeException('No target');
}

function selectorCandidate(string $code, string $value, bool $verified = true, ?string $normalized = null): array
{
    return ['value' => $value, 'normalized' => $normalized, 'documentCode' => $code, 'fileName' => $code . '.pdf', 'page' => 1, 'quote' => 'quote ' . $value, 'verified' => $verified, 'rejectReason' => $verified ? null : 'quote_not_found'];
}

$allCodes = ['02016', '03011', '03031', '04021', '04023', '04031', '04131', '09013', '11002', '11004'];

test('higher-priority document wins and the alternative stays', function () use ($allCodes): void {
    $result = (new PrioritySelector())->select(selectorTarget('2', 'party.name'), [
        selectorCandidate('04021', 'Xilong Machinery Equipment Co.LTD'),
        selectorCandidate('02016', 'Shandong Xilong Machinery Equipment Co. LTD'),
    ], $allCodes);
    same('found', $result['status']);
    same(['02016', 1, 'priority 1 (transport)'], [$result['selected']['documentCode'], $result['selected']['rank'], $result['selected']['reason']]);
    same(['02016', '04021'], array_column($result['candidates'], 'documentCode'));
    // Graph 2: waybills (rank 1) and the contract (rank 2); the invoice is outside the priority.
    same([true, true], array_column($result['priority'], 'present'));
});

test('different values in priority documents give conflict with the top priority selected', function () use ($allCodes): void {
    $result = (new PrioritySelector())->select(selectorTarget('8', 'party.street'), [
        selectorCandidate('03011', 'Микрорайон КОКТЕМ-1, дом 47, кв. 6'),
        selectorCandidate('04021', 'Tole bi street, building 49, office No. 1'),
    ], $allCodes);
    same(['conflict', '04021'], [$result['status'], $result['selected']['documentCode']]);
});

test('missing priority document falls through to the next priority', function (): void {
    $result = (new PrioritySelector())->select(selectorTarget('35', 'goods.grossMass'), [selectorCandidate('04131', '108', true, '108.00')], ['04021', '04131']);
    // Graph 35: waybills and the packing list share rank 1, the invoice is rank 2.
    same(['found', '04131', 1], [$result['status'], $result['selected']['documentCode'], $result['selected']['rank']]);
    same([true, true], array_column($result['priority'], 'present'));
});

test('value outside the priority is chosen only without priority values; rejected candidates are never chosen', function () use ($allCodes): void {
    $selector = new PrioritySelector();
    $outside = $selector->select(selectorTarget('22', 'declaration.invoiceCurrency'), [selectorCandidate('09013', 'CNY')], $allCodes);
    same(['found', 'outside priority (09013)', null], [$outside['status'], $outside['selected']['reason'], $outside['selected']['rank']]);
    $total = $selector->select(selectorTarget('22', 'declaration.invoiceTotal'), [selectorCandidate('04023', '44120.00'), selectorCandidate('04021', '33 920,00', true, '33920.00')], $allCodes);
    // Bank documents (04023) are outside the graph 22 priority: the invoice wins, the bank amount stays a variant without a conflict.
    same(['found', '04021'], [$total['status'], $total['selected']['documentCode']]);
    $rejected = $selector->select(selectorTarget('42', 'goods.invoiceValue'), [selectorCandidate('04021', '99999', false)], $allCodes);
    same(['not_found', 'all_rejected', null], [$rejected['status'], $rejected['reason'], $rejected['selected']]);
    same('no_candidates', $selector->select(selectorTarget('42', 'goods.invoiceValue'), [], $allCodes)['reason']);
});

test('equal numbers and contained names are the same fact, not a conflict', function () use ($allCodes): void {
    $selector = new PrioritySelector();
    same('found', $selector->select(selectorTarget('35', 'goods.grossMass'), [selectorCandidate('02016', '108 KGS', true, '108.00'), selectorCandidate('04131', '108')], $allCodes)['status']);
    same('found', $selector->select(selectorTarget('22', 'declaration.invoiceTotal'), [selectorCandidate('04021', '33 920,00'), selectorCandidate('03011', '33920')], $allCodes)['status']);
});

test('production card priorities: waybill for graph 2, contract for graph 9', function () use ($allCodes): void {
    $selector = new PrioritySelector();
    $sender = $selector->select(selectorTarget('2', 'party.name'), [selectorCandidate('04021', 'SELLER TRADING LTD'), selectorCandidate('02015', 'SHIPPER FACTORY CO')], [...$allCodes, '02015']);
    same(['found', '02015', 'SHIPPER FACTORY CO'], [$sender['status'], $sender['selected']['documentCode'], $sender['selected']['value']]);
    $financial = $selector->select(selectorTarget('9', 'party.name'), [selectorCandidate('04021', 'BUYER ONE LLP'), selectorCandidate('03011', 'BUYER TWO LLP')], $allCodes);
    same('03011', $financial['selected']['documentCode']);
});

test('a bill of lading fills graph 2 without a CMR; a classification decision fills graph 33 first', function (): void {
    $selector = new PrioritySelector();
    $sea = $selector->select(selectorTarget('2', 'party.name'), [selectorCandidate('02011', 'OCEAN SHIPPER LTD')], ['02011', '04021']);
    same(['found', '02011', 1], [$sea['status'], $sea['selected']['documentCode'], $sea['selected']['rank']]);
    $code = $selector->select(selectorTarget('33', 'goods.commodityCode'), [selectorCandidate('04021', '8483405900'), selectorCandidate('05013', '8483409000')], ['04021', '05013']);
    same(['05013', '8483409000'], [$code['selected']['documentCode'], $code['selected']['value']]);
});
