<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\GrossDistribution;
use Customs\Domain\MassNormalizer;
use Customs\Domain\ReviewValidator;
use Customs\FieldMapping\DraftFiller;
use Customs\FieldMapping\FieldCatalog;
use Customs\FieldMapping\MappingAssembler;

function massCodes(array $state, string $code): array
{
    return array_values(array_filter((new ReviewValidator())->validate($state)['errors'], fn($e) => $e['code'] === $code));
}

function mappedMass(string $value, string $quote, ?string $unitCount = null, ?string $normalized = null): ?string
{
    $filler = new DraftFiller();
    return (new ReflectionMethod($filler, 'mass'))->invoke($filler, ['value' => $value, 'normalized' => $normalized, 'quote' => $quote, 'unitCount' => $unitCount]);
}

function twoGoodsMasses(array $gross, array $net): array
{
    $s = completeDraftState(count($net));
    foreach ($net as $i => $value) { $s['draft']['goods'][$i]['netMass'] = $value; $s['draft']['goods'][$i]['grossMass'] = $gross[$i]; }
    return $s;
}

test('masses are converted to kilograms with 3 decimals, 6 below one gram', function (): void {
    same('1500.000', MassNormalizer::format(MassNormalizer::toKg(Brick\Math\BigDecimal::of('1.5'), 't')));
    same('0.000400', MassNormalizer::format('0.0004'));
    same('27660.000', MassNormalizer::format('27660'));
    same('0.250', MassNormalizer::format(MassNormalizer::toKg(Brick\Math\BigDecimal::of('250'), 'g')));
    same('1500', (new Customs\Domain\Normalizer())->decimal(['unit' => 'kg', 'type' => 'decimal'], '1.5', 'т', 'Вес брутто 1.5 т'));
    // Mapping: the unit printed with the value or right after it in the quote; the model's own conversion is not trusted.
    same('1500', mappedMass('1.5 т', 'Gross weight: 1.5 т'));
    same('1500', mappedMass('1.5', 'Gross weight 1.5 t', null, '1.5'));
    same('27660', mappedMass('27 660,000', 'Вес брутто 27 660,000 кг'));
    same('0.0004', mappedMass('0.4 g', 'N.W. 0.4 g'));
});

test('graph 38 from unit weight and quantity: 0.25 kg × 100 = 25.000', function (): void {
    same('25', mappedMass('0.25 kg', 'Net weight per unit 0.25 kg, 100 pcs', '100'));
    same('25.000', MassNormalizer::format(mappedMass('0.25 kg', 'Net weight per unit 0.25 kg, 100 pcs', '100')));
    $parsed = (new Customs\FieldMapping\ResponseParser())->parse(['candidates' => [['graphId' => '38', 'field' => 'goods.netMass', 'line' => 1, 'value' => '0.25 kg', 'documentCode' => '04131', 'fileName' => 'pl.pdf', 'page' => 1, 'quote' => '0.25 kg x 100', 'unitCount' => 100]], 'goodsLines' => [], 'documentRecords' => []]);
    same('100', $parsed['candidates'][0]['unitCount']);
});

test('graph 35 of one item is the waybill gross; several items take the packing list first', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['grossMass'] = null; unset($s['draft']['fieldStates']['goods/goods-1/grossMass']);
    $s['draft']['declaration']['grossMassTotal'] = '27660';
    same('27660', Customs\Domain\GraphDefaults::apply($s['draft'])['goods'][0]['grossMass']);
    $target = array_values(array_filter((new FieldCatalog())->targets(), fn($t) => $t['field'] === 'goods.grossMass'))[0];
    same('02015', $target['priority'][0]['codes'][0]);
    same(['04131', 1], [MappingAssembler::byGoodsCount($target, 2)['priority'][0]['codes'][0], MappingAssembler::byGoodsCount($target, 2)['priority'][0]['rank']]);
    same('02015', MappingAssembler::byGoodsCount($target, 1)['priority'][0]['codes'][0]);
    $total = array_values(array_filter((new FieldCatalog())->targets(), fn($t) => $t['field'] === 'declaration.grossMassTotal'))[0];
    same('declaration', json_decode((new Customs\FieldMapping\MappingRequestBuilder())->user(['documents' => []], [$total]), true)['fields'][0]['scope']);
});

test('gross below net is a graph 35 error; equal masses are allowed', function (): void {
    $s = twoGoodsMasses(['17'], ['18']);
    $errors = massCodes($s, 'GROSS_LESS_THAN_NET');
    same(1, count($errors)); same(['35', 'blocking', 'goods/goods-1/grossMass'], [$errors[0]['graphId'], $errors[0]['severity'], $errors[0]['address']]);
    same([], massCodes(twoGoodsMasses(['18'], ['18']), 'GROSS_LESS_THAN_NET'));
});

test('mass totals are reconciled with the waybill gross and the packing list net', function (): void {
    $s = twoGoodsMasses(['490', '500'], ['400', '450']);
    $s['draft']['declaration']['grossMassTotal'] = '1000';
    $s['draft']['declaration']['netMassTotal'] = '850';
    $gross = massCodes($s, 'GROSS_TOTAL_MISMATCH');
    same(1, count($gross)); same('warning', $gross[0]['severity']);
    truth(str_contains($gross[0]['message'], '990.000') && str_contains($gross[0]['message'], '1000.000'), $gross[0]['message']);
    same([], massCodes($s, 'NET_TOTAL_MISMATCH'));
    $s['draft']['declaration']['netMassTotal'] = '851';
    same(1, count(massCodes($s, 'NET_TOTAL_MISMATCH')));
});

test('gross distribution by net: 1000 → 333.333 / 666.667, applied only on confirmation', function (): void {
    $s = twoGoodsMasses([null, null], ['300', '600']);
    $s['draft']['declaration']['grossMassTotal'] = '1000';
    same(['total' => '1000.000', 'values' => ['goods-1' => '333.333', 'goods-2' => '666.667']], GrossDistribution::proposal($s['draft']));
    $hint = massCodes($s, 'GROSS_DISTRIBUTION');
    same(1, count($hint)); truth(str_contains($hint[0]['message'], '333.333 / 666.667'), $hint[0]['message']);
    same([null, null], array_column($s['draft']['goods'], 'grossMass'));
    $applied = GrossDistribution::apply($s);
    same(['333.333', '666.667'], array_column($applied['draft']['goods'], 'grossMass'));
    same('selected', $applied['draft']['fieldStates']['goods/goods-2/grossMass']['status']);
    same('1000.000', (string) ReviewValidator::sum(array_column($applied['draft']['goods'], 'grossMass')));
    same(null, GrossDistribution::proposal($applied['draft']));
    $three = twoGoodsMasses([null, null, null], ['1', '1', '1']);
    $three['draft']['declaration']['grossMassTotal'] = '1000';
    same(['333.333', '333.333', '333.334'], array_values(GrossDistribution::proposal($three['draft'])['values']));
    errorCode('GROSS_DISTRIBUTION_UNAVAILABLE', fn() => GrossDistribution::apply($applied));
});

test('editing graph 38 changes the weight-allocated costs of the next calculation', function (): void {
    $s = twoGoodsMasses(['200', '200'], ['100', '100']);
    $s['draft']['declaration']['freightApplicable'] = true;
    $s['draft']['costs'][] = ['id' => 'cost-freight', 'kind' => 'freight', 'direction' => 'addition', 'amount' => '1000', 'currency' => 'KZT', 'includedInPrice' => false, 'basis' => 'Тест', 'evidenceIds' => [], 'allocationBasis' => 'netMass', 'allocationConfirmed' => true, 'goodsIds' => ['goods-1', 'goods-2']];
    $calc = new Customs\Domain\Calculator();
    $before = $calc->calculate($s);
    $s['dataRevision'] = ($s['dataRevision'] ?? 1);
    $edited = (new Customs\Domain\Draft(new Customs\Domain\Registry()))->edit($s, 'goods.netMass', 'goods-1', '150');
    same('150', $edited['draft']['goods'][0]['netMass']);
    $after = $calc->calculate($edited);
    truth($before['items'][0]['customsValue'] !== $after['items'][0]['customsValue'], 'allocation follows the new net mass');
});

test('graph 22: currency and invoice total of the documents are reconciled with the draft', function (): void {
    $s = completeDraftState();
    $s['draft']['declaration']['invoiceCurrency'] = 'USD';
    $s['evidence']['e'] = ['documentName' => '04021-invoice.pdf', 'quote' => 'Total CNY'];
    $s['candidates']['c'] = ['id' => 'c', 'address' => 'declaration/_/invoiceCurrency', 'value' => 'CNY', 'valid' => true, 'evidenceIds' => ['e']];
    $currency = massCodes($s, 'CURRENCY_MISMATCH');
    same(1, count($currency)); truth(str_contains($currency[0]['message'], '04021-invoice.pdf'), $currency[0]['message']);
    // Graph 22 is the sum of graph 42 (separately invoiced transport is a cost, not a goods line).
    $total = Customs\Domain\GraphDefaults::apply($s['draft'])['declaration']['invoiceTotal'];
    $s['sourceValues']['declaration/_/invoiceTotal'] = [['document' => '04021-invoice.pdf', 'documentCode' => '04021', 'value' => '1']];
    $mismatch = massCodes($s, 'INVOICE_TOTAL_MISMATCH');
    same(1, count($mismatch)); truth(str_contains($mismatch[0]['message'], (string) $total), $mismatch[0]['message']);
    $s['sourceValues']['declaration/_/invoiceTotal'] = [['document' => '04021-invoice.pdf', 'documentCode' => '04021', 'value' => $total . '0']];
    same([], massCodes($s, 'INVOICE_TOTAL_MISMATCH'));
});

test('defaults: graph 54 place, graph B switch «Нет»; manual edits stay', function (): void {
    $draft = (new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty();
    $draft = Customs\Domain\GraphDefaults::apply($draft);
    same(['Казахстан, г. Алматы', false, 'profile'], [$draft['declaration']['signatoryPlace'], $draft['declaration']['paymentFactsAvailable'], $draft['fieldStates']['declaration/_/signatoryPlace']['status']]);
    $draft['declaration']['signatoryPlace'] = 'Казахстан, г. Астана'; $draft['fieldStates']['declaration/_/signatoryPlace'] = Customs\Domain\DeclarationDate::meta('manual');
    $draft['declaration']['paymentFactsAvailable'] = true; $draft['fieldStates']['declaration/_/paymentFactsAvailable'] = Customs\Domain\DeclarationDate::meta('manual');
    $draft = Customs\Domain\GraphDefaults::apply($draft);
    same(['Казахстан, г. Астана', true], [$draft['declaration']['signatoryPlace'], $draft['declaration']['paymentFactsAvailable']]);
});

test('graph 36 hint when an origin certificate is loaded', function (): void {
    $s = completeDraftState();
    same([], massCodes($s, 'PREFERENCE_CHECK'));
    $s['draft']['documents'][0]['kind'] = '06011';
    $hint = massCodes($s, 'PREFERENCE_CHECK');
    same(1, count($hint)); same(['36', 'warning'], [$hint[0]['graphId'], $hint[0]['severity']]);
});

test('graph 22.2 is the rounded sum of graph 42; an invoice total of 10 050,00 against 10 000,00 is only a warning', function (): void {
    $s = completeDraftState(2);
    $s['draft']['goods'][0]['invoiceValue'] = '4000.004'; $s['draft']['goods'][1]['invoiceValue'] = '6000';
    $s['draft'] = Customs\Domain\GraphDefaults::apply($s['draft']);
    same('10000.00', $s['draft']['declaration']['invoiceTotal']);
    $s['sourceValues']['declaration/_/invoiceTotal'] = [['document' => '04021-invoice.pdf', 'documentCode' => '04021', 'value' => '10050.00']];
    $mismatch = massCodes($s, 'INVOICE_TOTAL_MISMATCH');
    same(1, count($mismatch)); same('warning', $mismatch[0]['severity'] ?? 'warning');
    same('10000.00', Customs\Domain\GraphDefaults::apply($s['draft'])['declaration']['invoiceTotal']);
});

test('a single goods item takes the net total when the AI gave only the total; manual net and two goods are kept', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['netMass'] = null; unset($s['draft']['fieldStates']['goods/goods-1/netMass']);
    $s['draft']['declaration']['netMassTotal'] = '90';
    $draft = Customs\Domain\GraphDefaults::apply($s['draft']);
    same('90', $draft['goods'][0]['netMass']); same('linked', $draft['fieldStates']['goods/goods-1/netMass']['status']);
    $draft['declaration']['netMassTotal'] = '95';
    same('95', Customs\Domain\GraphDefaults::apply($draft)['goods'][0]['netMass']);
    $draft['goods'][0]['netMass'] = '88'; $draft['fieldStates']['goods/goods-1/netMass'] = ['status' => 'manual'];
    same('88', Customs\Domain\GraphDefaults::apply($draft)['goods'][0]['netMass']);
    $two = completeDraftState(2);
    foreach ($two['draft']['goods'] as $i => $g) { $two['draft']['goods'][$i]['netMass'] = null; unset($two['draft']['fieldStates']['goods/'.$g['id'].'/netMass']); }
    $two['draft']['declaration']['netMassTotal'] = '90';
    same([null, null], array_column(Customs\Domain\GraphDefaults::apply($two['draft'])['goods'], 'netMass'));
});
