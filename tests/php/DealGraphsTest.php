<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Export\DeclarationPrint;

// Graphs of the deal by section 8 of the prod cards: 24 as «nature feature», 54 printed by blocks with the identity document.
function dealModel(array $state): array
{
    $state['confirmed'] = $state['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($state);
    return (new DeclarationPrint())->model([...$state, 'calculation' => [...$calculation, 'consistent' => true]]);
}

test('EX-24: graph 24 reads «010 00» and prints both codes in their subdivisions', function (): void {
    $s = completeDraftState();
    $value = null;
    foreach ((new CompactGraphs())->project($s) as $item) if ($item['graphId'] === '24') $value = $item['value'];
    same('010 00', $value);
    same(['010', '00'], dealModel($s)['transaction']);
});

test('EX-54: graph 54 prints the representative, the signatory, the identity document (54.2а), the authority, place and date', function (): void {
    $d = ['representativeUsed' => true, 'representativeRegistry' => '0123', 'representativeContractNumber' => '15', 'representativeContractDate' => '2026-02-01',
        'signatoryLastName' => 'Иванов', 'signatoryFirstName' => 'Иван', 'signatoryMiddleName' => 'Иванович', 'signatoryPosition' => 'Специалист', 'signatoryContact' => '+7 701 000 00 00',
        'signatoryIdentityDocument' => 'Удостоверение личности № 012345678 от 01.01.2020',
        'authorityRequired' => true, 'authorityNumber' => '7', 'authorityDate' => '2026-01-10', 'authorityValidUntil' => '2026-12-31',
        'signatoryPlace' => 'Алматы', 'signatureDate' => '2026-12-20'];
    same(implode("\n", [
        'Реестр № 0123, договор № 15 от 01.02.2026',
        'ИВАНОВ Иван Иванович, Специалист, +7 701 000 00 00',
        'Удостоверение личности № 012345678 от 01.01.2020',
        'Доверенность № 7 от 10.01.2026 до 31.12.2026',
        'Алматы, 20.12.2026',
    ]), DeclarationPrint::signatureText($d));
    $d['representativeUsed'] = false; $d['authorityRequired'] = false; $d['signatoryIdentityDocument'] = null;
    same("ИВАНОВ Иван Иванович, Специалист, +7 701 000 00 00\nАлматы, 20.12.2026", DeclarationPrint::signatureText($d));
});

// Closing of group 7 (dt40-prod-conformance 7.8): positive EX cases of the prod cards on the KZ01-like draft;
// the negative EX-xx-02 cases are in DealChecksTest (VAL-20-01, 22-01, 24-01, 54-01, DTS-01, Expenses-01) and DeferralTest (VAL-B-01).
test('EX-11-01, EX-20-01, EX-22-01: graph 11 CN, graph 20 «CPT ALMATY», graph 22/23 «USD 37454,40 · 455,63»', function (): void {
    $m = dealModel(completeDraftState());
    same('CN', $m['tradeCountry']);
    same('CPT ALMATY', $m['delivery']);
    same(['USD', '37454,40', '455,63'], [$m['currency'], $m['invoiceTotal'], $m['rate']]);
});

test('EX-11-02: graph 11 is the country of the contract counterparty, not of its bank or of graph 15', function (): void {
    $s = completeDraftState(); $s['draft']['declaration']['dispatchCountry'] = 'HK';
    same('CN', dealModel($s)['tradeCountry']);
});

test('EX-B-01: graph B lists the payment documents and graph 48 stays empty without a deferral', function (): void {
    $s = completeDraftState();
    $s['draft']['declaration']['paymentFactsAvailable'] = true;
    $s['draft']['payments'] = [['id' => 'pay-1', 'code' => '1010', 'amount' => '25950.00', 'source' => 'bank', 'documentNumber' => 'ПП-1187', 'date' => '2026-12-10']];
    $m = dealModel($s);
    same([['1010', '25950,00', '398', '10.12.2026']], array_map(fn($p) => [$p['code'], $p['amount'], $p['currency'], $p['date']], $m['graphB']));
    same('', $m['deferment']);
    $s['draft']['facts']['delay'] = ['value' => 'deferral', 'source' => 'user', 'evidenceIds' => []];
    $s['draft']['declaration']['deferredPaymentCode'] = '5010'; $s['draft']['declaration']['deferredDeadlines'] = ['2027-03-15'];
    $s['draft']['documents'][] = ['id' => 'doc-deferral', 'kind' => '07022', 'number' => '12-34/567', 'date' => '2026-12-10', 'goodsIds' => [], 'documentIds' => []];
    $s['draft'] = Customs\Domain\Facts::apply($s['draft']);
    same('5010-15.03.2027', dealModel($s)['deferment']);
});

test('EX-DTS-01: procedure 40 with method 1 and no exception is declared by DTS-1 without DTS errors', function (): void {
    $s = completeDraftState();
    same('1', $s['draft']['goods'][0]['valuationMethod']);
    same([], array_values(array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'], fn($e) => str_starts_with((string)($e['rule'] ?? ''), 'VAL-DTS'))));
});

test('EX-Expenses-01: 1000 KZT allocated in shares 1:3 gives 250 and 750', function (): void {
    $allocate = new ReflectionMethod(Customs\Domain\Calculator::class, 'allocate');
    $parts = $allocate->invoke(new Customs\Domain\Calculator(), '1000.00', ['goods-1' => '1', 'goods-2' => '3']);
    same(['goods-1' => '250.00', 'goods-2' => '750.00'], array_map(fn($v) => (string)$v, $parts));
});
