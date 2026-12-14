<?php
declare(strict_types=1);

use Customs\FieldMapping\QuoteVerifier;

function quoteVerifier(): QuoteVerifier
{
    return new QuoteVerifier(json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR));
}

test('quote found on the cited page with the value inside is verified', function (): void {
    $result = quoteVerifier()->verify('02016-СМР.pdf', '02016', 1, '21.Автомобиль №汽车号 553AID19', '553AID19');
    same([true, null, '02016', 1, false], [$result['verified'], $result['reason'], $result['documentCode'], $result['page'], $result['pageCorrected']]);
});

test('line breaks, extra spaces, quote marks and case differences are tolerated', function (): void {
    $verifier = quoteVerifier();
    truth($verifier->verify('02016-СМР.pdf', '02016', 1, "Наименование 名称   shandong xilong machinery equipment co. ltd", "Shandong Xilong Machinery\nEquipment Co. LTD")['verified'], 'Whitespace and case');
    truth($verifier->verify('03011-2500KCNY-GenlContract SHXL-GFX2026-03 dd 06aug26-Final.pdf', '03011', 1, 'Товарищество с ограниченной ответственностью "GeoFix"', 'GeoFix')['verified'], 'Guillemets vs straight quotes');
});

test('quote inside an HTML-derived table row is verified regardless of cell separators', function (): void {
    $result = quoteVerifier()->verify('04021-ИНВОЙС.pdf', '04021', 1, '1 3222329874 Travel reducer / Бортовой редуктор наземной буровой машины на гусеничном ходу 8483405900', '8483405900');
    truth($result['verified'], 'Table row quote');
    truth(quoteVerifier()->verify('04021-ИНВОЙС.pdf', '04021', 1, '| ¥ 33 920,00 | ¥ 33 920,00 |', '33920.00', 'decimal')['verified'], 'Digits ignore thousand separators');
});

test('invented quote, value outside quote and unknown document are rejected with reasons', function (): void {
    $verifier = quoteVerifier();
    same('quote_not_found', $verifier->verify('04021-ИНВОЙС.pdf', '04021', 1, 'Total amount: 44 120,00 CNY', '44120')['reason']);
    same('value_not_in_quote', $verifier->verify('04021-ИНВОЙС.pdf', '04021', 1, 'Country of origin: China', 'Germany')['reason']);
    same('unknown_document', $verifier->verify('invoice-copy.pdf', '01401', 1, 'x', 'x')['reason']);
});

test('wrong page is corrected when the quote is elsewhere in the same document; unique code resolves a missing file name', function (): void {
    $result = quoteVerifier()->verify(null, '03011', 1, 'Bank account: 377510100100402211', '377510100100402211');
    same([true, 5, true, '03011-2500KCNY-GenlContract SHXL-GFX2026-03 dd 06aug26-Final.pdf'], [$result['verified'], $result['page'], $result['pageCorrected'], $result['fileName']]);
    truth(quoteVerifier()->verify('04131-УПАКОВОЧНЫЙ.pdf', null, null, 'Consignee /buyer', null)['verified'], 'Value is optional');
    truth(quoteVerifier()->verify('04131-УПАКОВОЧНЫЙ.pdf', '04131', 1, 'A Wooden Box', 'false', 'boolean')['verified'], 'Boolean values are not searched in the quote');
});

test('punctuation added at the ends of a quote does not reject it', function (): void {
    truth(quoteVerifier()->verify('11002-ДОГОВОР GEOFIX.PDF', '11002', 1, '«6» апреля 2025 г.', null)['verified'], 'Trailing period');
});

test('identifiers split by OCR whitespace still match the joined value', function (): void {
    truth(quoteVerifier()->verify('09013- транзитная декларация.pdf', '09013', 1, '№ 39857505/ 26/00', '39857505/26/00')['verified'], 'Split identifier');
});

test('quote marks and punctuation inside the printed value do not reject it, but a different value still does', function (): void {
    truth(Customs\FieldMapping\QuoteVerifier::valueInQuote('13 февраля 2026 г', '«13» февраля 2026 г'), 'Guillemets around the day');
    truth(!Customs\FieldMapping\QuoteVerifier::valueInQuote('ST. BEREZHINSKY ALEXEY FEDOROVICH, 47', 'BEREZHINSKY ALEXEY FEDOROVICH, 47'), 'Added words are rejected');
    truth(!Customs\FieldMapping\QuoteVerifier::valueInQuote('哈萨克斯坦(KAZ)', '(KAZ)哈萨克斯坦'), 'Reordered value is rejected');
});

test('a table row quote with merged words or cell line breaks is verified; invented text is not', function (): void {
    $ocr = ['documents' => [['fileName' => '04131-упаковочный лист.pdf', 'documentCode' => '04131', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "| 1 | 11KB-11032 | COUPLING / Эластичная<br>соединительная муфта<br>гидронасоса сталь/пластик для<br>гусеничного экскаватора | A Cartoon Box | 1 | 19 | 17 | 32*32*14 |\n| Total | 1BOX | 1PCS | 19 | 17 | 0,010 |"]]]]];
    $verifier = new QuoteVerifier($ocr);
    $row = '| 1 | 11KB-11032 | COUPLING / Эластичная соединительная муфта гидронасоса сталь/пластик длягусеничного экскаватора | A Cartoon Box | 1 | 19 | 17 | 32*32*14 |';
    truth($verifier->verify('04131-упаковочный лист.pdf', '04131', 1, $row, '17', 'decimal')['verified'], 'Merged words in a long quote');
    truth($verifier->verify('04131-упаковочный лист.pdf', '04131', 1, 'сталь/пластик для гусеничного экскаватора', null)['verified'], 'Line break tag inside a cell');
    same('quote_not_found', $verifier->verify('04131-упаковочный лист.pdf', '04131', 1, 'длягусеничного трактора', null)['reason']);
    same('quote_not_found', $verifier->verify('04131-упаковочный лист.pdf', '04131', 1, '| 1 | 11KB-11032 | 25 | 17 |', '25', 'decimal')['reason']);
});

test('Latin and Cyrillic look-alike letters in a quote are the same letter', function (): void {
    $ocr = ['documents' => [['fileName' => '02017-AWB.pdf', 'documentCode' => '02017', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => 'Рейс 8217Орын бронирования']]]]];
    $result = (new QuoteVerifier($ocr))->verify('02017-AWB.pdf', '02017', 1, 'Рейс 8217Oрын', '8217');
    same([true, null], [$result['verified'], $result['reason']]);
});

test('a table value cited with its column header from another row is verified; missing cells are not', function (): void {
    $ocr = ['documents' => [['fileName' => '04021-инвойс.pdf', 'documentCode' => '04021', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "| No | ITEM | QUANTITY(pcs) | UNIT PRICE(CNY) |\n|---|---|---|---|\n| 1 | 11KB-11032 | 1 | ¥ 1 380,00 |"]]]]];
    $verifier = new QuoteVerifier($ocr);
    truth($verifier->verify('04021-инвойс.pdf', '04021', 1, 'QUANTITY(pcs) | 1', '1', 'decimal')['verified'], 'Header and cell in different rows');
    truth($verifier->verify('04021-инвойс.pdf', '04021', 1, 'UNIT PRICE(CNY) | ¥ 1 380,00', 'CNY')['verified'], 'Currency header and price cell');
    same('quote_not_found', $verifier->verify('04021-инвойс.pdf', '04021', 1, 'QUANTITY(pcs) | 7', '7', 'decimal')['reason']);
    same('quote_not_found', $verifier->verify('04021-инвойс.pdf', '04021', 1, '1 | QUANTITY(pcs)', '1', 'decimal')['reason']);
});
