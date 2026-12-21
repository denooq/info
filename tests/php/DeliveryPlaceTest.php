<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\FieldMapping\DraftFiller;

test('graph 20 place is read from the quote of the delivery code', function (): void {
    same('China', DraftFiller::placeFromQuote('EXW PRICE China'));
    same('ALMATY', DraftFiller::placeFromQuote('Terms of delivery: CPT ALMATY, INCOTERMS 2020'));
    same('Huaibei', DraftFiller::placeFromQuote('FCA Huaibei (Incoterms 2010)'));
    same('Шанхай', DraftFiller::placeFromQuote('условия поставки FOB Шанхай'));
    same(null, DraftFiller::placeFromQuote('EXW'));
    same(null, DraftFiller::placeFromQuote('Total 123'));
    same(null, DraftFiller::placeFromQuote('Условия поставки EXW, если иное не указано в Инвойсе'));
    same(null, DraftFiller::placeFromQuote('FCA unless otherwise stated'));
});

test('graph 29 without document variants offers the customs offices of the consignee city', function (): void {
    same('АЛМАТЫ', Customs\Domain\CompactGraphs::cyrillic('ALMATY'));
    same('ШЫМКЕНТ', Customs\Domain\CompactGraphs::cyrillic('Shymkent'));
    same('КОСТАНАЙ', Customs\Domain\CompactGraphs::cyrillic('KOSTANAY'));
    $s = completeDraftState();
    foreach (['borderOfficeCode', 'borderOfficeCountry', 'borderOfficeName'] as $key) $s['draft']['declaration'][$key] = null;
    unset($s['draft']['graphTexts']['graph/29/_']);
    foreach ($s['draft']['parties'] as &$party) if ($party['role'] === 'consignee') { $party['city'] = 'ALMATY'; $party['sameAsRole'] = null; }
    unset($party);
    $item = (new Customs\Domain\CompactGraphs())->item($s, '29', null);
    truth($item['choices'] !== [], 'Suggestions');
    foreach ($item['choices'] as $choice) truth(str_contains($choice['value'], 'АЛМАТ'), $choice['value']);
    same('missing', $item['status'], 'A suggestion is not chosen by itself');
    $s = (new Customs\Domain\GraphEdits())->edit($s, '29', null, '', $item['choices'][0]['id']);
    same($item['choices'][0]['officeCode'], $s['draft']['declaration']['borderOfficeCode']);
});
