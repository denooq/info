<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Calculator;
use Customs\Domain\ReviewValidator;
use Customs\Export\XmlProfiles;

// dt40-prod-conformance 8.6: our XML of a draft filled with the values of a filed DT matches the filed DT and DTS of Keden.
function filedXml(array $s): array
{
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Calculator())->calculate($s);
    $snapshot = (new Customs\Export\Snapshot())->confirm($s, $s['calculation']['hash'])['confirmed'];
    $paths = [];
    foreach ((new XmlProfiles())->serialize($snapshot) as $name => $xml) {
        $doc = new DOMDocument(); $doc->loadXML($xml); $paths[$name] = new DOMXPath($doc);
    }
    return [$paths['declaration.xml'], $paths['customs-value-declaration.xml'], $s];
}

/** Text values of the elements at a path of local names, e.g. "GDGoodsItemDetails/IPOCode". */
function filedValues(DOMXPath $x, string $path): array
{
    $expr = '//'.implode('/', array_map(fn(string $p): string => $p === '*' ? '*' : "*[local-name()='$p']", explode('/', $path)));
    return array_map(fn(DOMNode $n): string => $n->textContent, iterator_to_array($x->query($expr)));
}

test('XML numbers as filed: masses and payments without trailing zeros, zero payments left out', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['grossMass'] = '834.210'; $s['draft']['goods'][0]['netMass'] = '772.800';
    [$dt] = filedXml($s);
    same(['834.21'], filedValues($dt, 'GDGoodsItemDetails/UnifiedGrossMassMeasure'));
    same(['772.8'], filedValues($dt, 'GDGoodsItemDetails/UnifiedNetMassMeasure'));
    foreach (filedValues($dt, 'CustomsPaymentDetails/CAPaymentNAmount') as $amount) truth(!preg_match('/\.\d*0$/', $amount) && $amount !== '0', $amount);
    same(XmlProfiles::number(Brick\Math\BigDecimal::of('12975.00')), '12975');
    same(XmlProfiles::number(Brick\Math\BigDecimal::of('1000')), '1000');
    same([['code' => '5060', 'amount' => '1.00']], XmlProfiles::payments([['code' => '2010', 'amount' => '0.00'], ['code' => '5060', 'amount' => '1.00']]));
});

test('XML fee 1010 is «S <МРП multiplier>» without a base and every payment row carries the method «ИУ»', function (): void {
    [$dt, , $s] = filedXml(completeDraftState());
    same(['S'], array_values(array_filter(filedValues($dt, 'EffectiveCustomsRateDetails/DutyTaxFeeRateKindCode'), fn($k) => $k === 'S')));
    $fee = $dt->query("//*[local-name()='CustomsPaymentDetails'][*[local-name()='CustomsTaxModeCode']='1010']")->item(0);
    same(0, $dt->query("*[local-name()='TaxBaseMeasure']", $fee)->length);
    same((string)$s['calculation']['statutoryRules']['feeMultiplier'], $dt->evaluate("string(*[local-name()='EffectiveCustomsRateDetails']/*[local-name()='DutyTaxFeeRateValue'])", $fee));
    $rows = $dt->query("//*[local-name()='CustomsPaymentDetails']")->length;
    same(array_fill(0, $rows, 'ИУ'), filedValues($dt, 'CustomsPaymentDetails/CustomsTaxPaymentFeatureCode'));
});

test('fee 1010 per goods item as Keden: equal shares rounded half up, the last item takes the rest', function (): void {
    $ids = array_map(fn($i) => 'g'.$i, range(1, 19));
    $shares = Calculator::feeShares('25950', $ids);
    same(array_fill(0, 18, '1365.79'), array_slice(array_values($shares), 0, 18));
    same('1365.78', $shares['g19']);
    $shares = Calculator::feeShares('25950', array_slice($ids, 0, 11));
    same('2359.09', $shares['g1']); same('2359.10', $shares['g11']);
    same('25950.00', (string)array_reduce($shares, fn($c, $v) => Brick\Math\BigDecimal::of($c)->plus($v), '0'));
});

test('XML writes a graph 44 document without goods ids for every goods item, ordered by kind code', function (): void {
    $s = completeDraftState(2);
    foreach ($s['draft']['documents'] as &$doc) $doc['goodsIds'] = [];
    unset($doc);
    $kinds = array_column($s['draft']['documents'], 'kind'); sort($kinds);
    [$dt] = filedXml($s);
    foreach ($dt->query("//*[local-name()='GDGoodsItemDetails']") as $item) {
        same($kinds, array_map(fn($n) => $n->textContent, iterator_to_array($dt->query("*[local-name()='PresentedDocDetails']/*[local-name()='DocKindCode']", $item))));
    }
    truth(XmlProfiles::covers(['goodsIds' => []], 'any'));
    truth(!XmlProfiles::covers(['goodsIds' => ['a']], 'b'));
});

test('XML graph 41 is the goods item GoodsMeasure; graph 31 group measure is the description quantity', function (): void {
    $s = completeDraftState();
    $g = &$s['draft']['goods'][0];
    $g['additionalUnitRequired'] = true; $g['additionalQuantity'] = '56'; $g['additionalUnit'] = '796';
    $g['descriptionQuantity'] = '2000'; $g['descriptionUnit'] = 'шт.';
    unset($g);
    [$dt] = filedXml($s);
    $item = $dt->query("//*[local-name()='GDGoodsItemDetails']")->item(0);
    $measure = $dt->query("*[local-name()='GoodsMeasureDetails']/*[local-name()='GoodsMeasure']", $item)->item(0);
    truth($measure instanceof DOMElement);
    same('56', $measure->textContent); same('796', $measure->getAttribute('measurementUnitCode'));
    same('UnifiedNetMassMeasure', $dt->evaluate("local-name(*[local-name()='GoodsMeasureDetails']/preceding-sibling::*[1])", $item));
    $group = $dt->query("*[local-name()='GoodsItemGroupDetails']//*[local-name()='GoodsMeasure']", $item)->item(0);
    same('2000', $group->textContent); same('796', $group->getAttribute('measurementUnitCode'));
    same(['13.5', '166'], XmlProfiles::descriptionMeasure(['descriptionQuantity' => null, 'descriptionUnit' => null, 'netMass' => '13.500']));
});

test('XML short country names, «БИН» of the declarant and the consignor, the representative contract and the power of attorney', function (): void {
    $s = completeDraftState();
    $v = &$s['draft']['declaration'];
    $v['representativeUsed'] = true; $v['representativeRegistry'] = '166'; $v['representativeContractNumber'] = '166А/2025/0008'; $v['representativeContractDate'] = '2025-12-23';
    $v['authorityRequired'] = true; $v['authorityNumber'] = '2'; $v['authorityDate'] = '2026-01-01'; $v['authorityValidUntil'] = '2026-12-31';
    unset($v);
    $s['draft']['goods'][0]['grade'] = 'ОТСУТСТВУЕТ'; $s['draft']['goods'][0]['standard'] = 'ОТСУТСТВУЕТ';
    [$dt] = filedXml($s);
    same(['КИТАЙ'], filedValues($dt, 'GDGoodsItemDetails/OriginCountryDetails/ShortCountryName'));
    truth(filedValues($dt, 'DepartureCountryDetails/ShortCountryName') !== []);
    same([], filedValues($dt, 'TradeCountryDetails/ShortCountryName'));
    same(['БИН'], filedValues($dt, 'DeclarantDetails/CAUniqueCustomsNumberId'));
    same(['БИН'], filedValues($dt, 'ConsignorDetails/CAUniqueCustomsNumberId'));
    same(['ДОГОВОР', '166А/2025/0008', '2025-12-23'], filedValues($dt, 'RepresentativeContractDetails/*'));
    same(['ДОВЕРЕННОСТЬ'], filedValues($dt, 'PowerOfAttorneyDetails/DocName'));
    same(['ОТСУТСТВУЕТ'], filedValues($dt, 'CommodityDescriptionDetails/ProductSortName'));
    same(['ОТСУТСТВУЕТ'], filedValues($dt, 'CommodityDescriptionDetails/StandardName'));
});

test('DTS as filed: invoices, contracts and answers 7-9 in method 1, brokerage and transport per goods item, sheet 2', function (): void {
    $s = completeDraftState(2);
    $s['draft']['costs'] = [
        ['id' => 'cost-f', 'kind' => 'freight', 'direction' => 'addition', 'amount' => '1000.00', 'currency' => 'KZT', 'includedInPrice' => false, 'basis' => 'ДТС', 'evidenceIds' => [], 'allocationBasis' => 'manual', 'allocationConfirmed' => true, 'goodsIds' => ['goods-1'], 'allocations' => ['goods-1' => '1000.00']],
        ['id' => 'cost-b', 'kind' => 'sellingCommission', 'direction' => 'addition', 'amount' => '20.00', 'currency' => 'KZT', 'includedInPrice' => false, 'basis' => 'ДТС', 'evidenceIds' => [], 'allocationBasis' => 'manual', 'allocationConfirmed' => true, 'goodsIds' => ['goods-1'], 'allocations' => ['goods-1' => '20.00']],
    ];
    $ids = array_column($s['draft']['goods'], 'id');
    if ($ids[0] !== 'goods-1') foreach ($s['draft']['costs'] as &$c) { $c['goodsIds'] = [$ids[0]]; $c['allocations'] = [$ids[0] => $c['amount']]; }
    unset($c);
    [, $dts] = filedXml($s);
    $invoices = filedValues($dts, 'CVDMethod1Details/PaymentInvoiceDetails/DocKindCode');
    foreach ($invoices as $kind) truth(in_array($kind, ['04021', '04022', '04023', '04031'], true), $kind);
    foreach (filedValues($dts, 'CVDMethod1Details/ContractDetails/DocKindCode') as $kind) truth(in_array($kind, ['03011', '03012'], true), $kind);
    same(['0'], filedValues($dts, 'BuyerSellerRelationDetails/RelationIndicator'));
    same(['0', '0'], filedValues($dts, 'GoodsUseRestrictionDetails/*'));
    same(['0', '0', '0'], filedValues($dts, 'BuyerSellerRoyaltyFeeDetails/*'));
    same(['20'], filedValues($dts, 'Method1AddCostsDetails/BrokerageAmount'));
    same(['1000'], filedValues($dts, 'Method1AddCostsDetails/TransportValueAmount'));
    // Amounts as filed: without trailing zeros; only the basis total keeps two decimals.
    same(filedValues($dts, 'Method1AddCostsDetails/TotalAmount'), array_map(fn(string $v): string => XmlProfiles::number(Brick\Math\BigDecimal::of($v)), filedValues($dts, 'Method1AddCostsDetails/TotalAmount')));
    same([], filedValues($dts, 'Method1AddCostsDetails/PlaceName'));
    same(['2', '2'], filedValues($dts, 'CVDGoodsItemDetails/PageOrdinal'));
});

test('DTS graph 7a «yes» needs 7b/7c, which the sample XML has no elements for: explicit unsupported branch', function (): void {
    $s = completeDraftState(); $s['draft']['declaration']['dtsRelatedParties'] = true;
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Calculator())->calculate($s);
    $snapshot = $s; $snapshot['data'] = ['draft' => $s['draft'], 'calculation' => $s['calculation']];
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => (new XmlProfiles())->requireSupported($snapshot));
});

test('graph 36: a zero ad valorem duty is «ZZ» (XML «Z») and needs no graph 34b; a rate brings back «ОО»', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['commodityCode'] = '8473299000';
    // The default «ОО» of the profile (not a user's choice) follows the rate.
    $s['draft']['fieldStates']['goods/'.$s['draft']['goods'][0]['id'].'/preferenceDuty']['status'] = 'profile';
    $calculated = (new Customs\Domain\StatutoryRules())->apply($s);
    [$dt] = filedXml($calculated);
    same('ZZ', $calculated['draft']['goods'][0]['preferenceDuty'] ?? null);
    same(['Z'], filedValues($dt, 'PreferenceDetails/CustomsDutyPrefCode'));
    same([], array_values(array_filter((new ReviewValidator())->validate($calculated)['errors'], fn($e) => str_contains($e['address'], 'preferentialOrigin'))));
    same([], array_values(array_filter(filedValues($dt, 'CustomsPaymentDetails/CustomsTaxModeCode'), fn($c) => $c === '2010')));
    $back = $calculated; $back['draft']['goods'][0]['commodityCode'] = '2915310000';
    same('ОО', (new Customs\Domain\StatutoryRules())->apply($back)['draft']['goods'][0]['preferenceDuty']);
});

test('CROSS-12: warnings («Предупреждение») are shown but do not block the files; errors do', function (): void {
    $v = new ReviewValidator();
    $s = completeDraftState(); $s['draft']['declaration']['packageCount'] = 99;
    $warnings = array_values(array_filter($v->validate($s)['errors'], fn($e) => ($e['level'] ?? null) === 'warning'));
    same(['VAL-06'], array_values(array_unique(array_map(fn($e) => substr((string)($e['rule'] ?? ''), 0, 6), $warnings))));
    $v->requireComplete($s);
    $s['draft']['documents'] = array_values(array_filter($s['draft']['documents'], fn($d) => $d['kind'] !== '04021'));
    errorCode('DECLARATION_INVALID', fn() => $v->requireComplete($s));
});
