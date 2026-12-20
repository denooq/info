<?php
declare(strict_types=1);

use Customs\FieldMapping\DocumentLines;
use Customs\FieldMapping\MappingAssembler;
use Customs\FieldMapping\MappingRequestBuilder;
use Customs\FieldMapping\QuoteVerifier;
use Customs\FieldMapping\ResponseParser;

function labelledOcr(): array
{
    return ['documents' => [
        ['documentId' => 'a', 'fileName' => '02016-СМР.pdf', 'documentCode' => '02016', 'documentName' => 'CMR', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "CMR № 0995\n\nОтправитель: Shandong Xilong\nАвтомобиль 553AID19\nCountry of origin: China"]]],
        ['documentId' => 'x', 'fileName' => 'failed.pdf', 'documentCode' => '01401', 'documentName' => 'Сертификат', 'status' => 'failed', 'pages' => []],
        ['documentId' => 'b', 'fileName' => '04021-инвойс.pdf', 'documentCode' => '04021', 'documentName' => 'Инвойс', 'status' => 'recognized', 'pages' => [['page' => 1, 'text' => "# Invoice SD20261122\n![img-0.jpeg](img-0.jpeg)\nDate: NOVEMBER 16, 2026\n| No. | ARTICLE | DESCRIPTION | QUANTITY(pcs) | AMOUNT(CNY) |\n|---|---|---|---|---|\n| 1 | 11KB-11032 | COUPLING / Эластичная муфта | 1 | ¥ 1 380,00 |\nTotal: ¥ 1 380,00"]]],
    ]];
}

test('documents get aliases d1…dN and non-empty page lines get stable L numbers without image placeholders', function (): void {
    $lines = new DocumentLines(labelledOcr());
    same(['d1', 'd2'], array_keys($lines->documents()));
    same('d2', $lines->alias('04021-инвойс.pdf'));
    $page = $lines->page('d2', 1);
    same('| 1 | 11KB-11032 | COUPLING / Эластичная муфта | 1 | ¥ 1 380,00 |', $page[5]);
    same($page, (new DocumentLines(labelledOcr()))->page('d2', 1));
    same("L1 CMR № 0995\nL2 Отправитель: Shandong Xilong", implode("\n", array_slice(explode("\n", DocumentLines::numbered(labelledOcr()['documents'][0]['pages'][0]['text'])), 0, 2)));
    $request = json_decode((new MappingRequestBuilder())->user(labelledOcr(), []), true, 512, JSON_THROW_ON_ERROR);
    same(['d1', 'd2'], array_column($request['documents'], 'id'));
    truth(str_contains($request['documents'][1]['pages'][0]['lines'], "L5 | 1 | 11KB-11032 |"), 'Invoice row carries its label');
    truth(!str_contains($request['documents'][1]['pages'][0]['lines'], 'img-0'), 'Image placeholder dropped');
});

test('labels parse single lines and ranges; anything else is not a label', function (): void {
    same(['document' => 'd2', 'page' => 1, 'from' => 14, 'to' => 14], DocumentLines::parse('d2.p1.L14'));
    same(['document' => 'd2', 'page' => 3, 'from' => 7, 'to' => 9], DocumentLines::parse(' D2.p3.L7-L9 '));
    same(['document' => 'd1', 'page' => 1, 'from' => 7, 'to' => 8], DocumentLines::parse('d1.p1.L7-8'));
    foreach (['d2.p1', 'invoice.pdf p1 L4', 'd2.p0.L1', 'd2.p1.L9-L7', 'd2.p1.L', null, 14] as $garbage) same(null, DocumentLines::parse($garbage));
    same('d2.p1.L7-L9', DocumentLines::label(DocumentLines::parse('d2.p1.L7-9')));
});

test('parser takes the label instead of the quote and marks a broken label as malformed', function (): void {
    $parsed = (new ResponseParser())->parse([
        'goodsLines' => [['line' => 1, 'description' => 'COUPLING', 'at' => 'd2.p1.L5'], ['line' => 2, 'description' => 'X', 'at' => 'line five']],
        'documentRecords' => [['document' => 'D2', 'number' => 'SD20261122', 'numberAt' => 'd2.p1.L1', 'date' => '2026-11-16', 'dateAt' => 'd2.p1.L2']],
        'candidates' => [
            ['graphId' => '31', 'field' => 'goods.article', 'line' => 1, 'value' => '11KB-11032', 'at' => 'd2.p1.L5'],
            ['graphId' => '31', 'field' => 'goods.article', 'line' => 1, 'value' => '11KB-11032', 'at' => 'L5'],
        ],
    ]);
    same(['document' => 'd2', 'page' => 1, 'from' => 5, 'to' => 5], $parsed['candidates'][0]['at']);
    same([null, 1, false, null], [$parsed['candidates'][0]['quote'], $parsed['candidates'][0]['page'], $parsed['candidates'][0]['trailer'], $parsed['candidates'][0]['normalized']]);
    same(['d2', null, 1], [$parsed['documentRecords'][0]['document'], $parsed['documentRecords'][0]['fileName'], $parsed['documentRecords'][0]['numberAt']['from']]);
    same(1, count($parsed['goodsLines']));
    same(['invalid_at', 'invalid_at'], array_column($parsed['malformed'], 'reason'));
});

test('a value is verified against its labelled line, a counting slip of up to two lines is corrected, an invented value is not', function (): void {
    $verifier = new QuoteVerifier(labelledOcr());
    $exact = $verifier->verifyAt(DocumentLines::parse('d1.p1.L3'), '553AID19');
    same([true, null, '02016-СМР.pdf', '02016', 1, 'Автомобиль 553AID19', 'd1.p1.L3', false], [$exact['verified'], $exact['reason'], $exact['fileName'], $exact['documentCode'], $exact['page'], $exact['quote'], $exact['at'], $exact['lineCorrected']]);
    $slip = $verifier->verifyAt(DocumentLines::parse('d1.p1.L2'), '553AID19');
    same([true, 'd1.p1.L3', true], [$slip['verified'], $slip['at'], $slip['lineCorrected']]);
    $range = $verifier->verifyAt(DocumentLines::parse('d1.p1.L2-L3'), 'Shandong Xilong Автомобиль');
    truth($range['verified'], 'Value across a line range');
    $invented = $verifier->verifyAt(DocumentLines::parse('d1.p1.L3'), 'KC908');
    same([false, 'value_not_in_line', 'Автомобиль 553AID19'], [$invented['verified'], $invented['reason'], $invented['quote']]);
    same('line_not_found', $verifier->verifyAt(DocumentLines::parse('d1.p1.L40'), '553AID19')['reason']);
    same('line_not_found', $verifier->verifyAt(DocumentLines::parse('d9.p1.L1'), 'x')['reason']);
    // A one-page document: another page number points at its only page (field-mapping-v5); a value not there is still rejected.
    same(['value_not_in_line', true], [($p = $verifier->verifyAt(DocumentLines::parse('d1.p2.L1'), 'KC908'))['reason'], $p['pageCorrected']]);
    $page = $verifier->verifyAt(DocumentLines::parse('d1.p2.L3'), '553AID19');
    same([true, 1, 'd1.p1.L3', true], [$page['verified'], $page['page'], $page['at'], $page['pageCorrected']]);
    // The amount stands in the goods row (L5), three lines from the cited date line: the page is not searched.
    same('value_not_in_line', $verifier->verifyAt(DocumentLines::parse('d2.p1.L2'), '1380.00', 'decimal')['reason']);
    truth($verifier->verifyAt(DocumentLines::parse('d2.p1.L5'), '1380.00', 'decimal')['verified'], 'Number rules of the quote check apply');
});

test('a long source line becomes an evidence quote of at most 250 characters around the value', function (): void {
    $line = str_repeat('Bank details and conditions ', 20) . 'ARTICLE 11KB-11032 ' . str_repeat('tail text ', 30);
    $quote = QuoteVerifier::excerpt($line, '11KB-11032');
    truth(str_contains($quote, '11KB-11032') && mb_strlen($quote) <= QuoteVerifier::QUOTE_LENGTH + 2, 'Cut around the value');
    truth(str_starts_with($quote, '…') && str_ends_with($quote, '…'), 'Cut marks');
});

test('a v3 answer assembles evidence with file, page and source line; graph 44 resolves the document alias', function (): void {
    $model = (new ResponseParser())->parse([
        'goodsLines' => [['line' => 1, 'description' => 'COUPLING', 'at' => 'd2.p1.L5']],
        'documentRecords' => [['document' => 'd2', 'number' => 'SD20261122', 'numberAt' => 'd2.p1.L1', 'date' => '2026-11-16', 'dateAt' => 'd2.p1.L2'], ['document' => 'd1', 'number' => '0995', 'numberAt' => 'd2.p1.L1']],
        'candidates' => [['graphId' => '31', 'field' => 'goods.article', 'line' => 1, 'value' => '11KB-11032', 'at' => 'd2.p1.L4']],
    ]);
    $mapping = (new MappingAssembler())->assemble(labelledOcr(), [...$model, 'usage' => [], 'model' => 'm', 'provider' => 'p', 'requests' => []], '2026-12-14');
    same(['found', '04021-инвойс.pdf', 1], [$mapping['goods'][0]['status'], $mapping['goods'][0]['fileName'], $mapping['goods'][0]['page']]);
    same('| 1 | 11KB-11032 | COUPLING / Эластичная муфта | 1 | ¥ 1 380,00 |', $mapping['goods'][0]['quote']);
    $article = array_values(array_filter($mapping['fields'], static fn(array $field): bool => $field['field'] === 'goods.article' && $field['line'] === 1))[0];
    $candidate = $article['candidates'][0];
    same([true, '04021-инвойс.pdf', '04021', 1], [$candidate['verified'], $candidate['fileName'], $candidate['documentCode'], $candidate['page']]);
    truth(str_contains($candidate['quote'], '11KB-11032'), 'Quote is the source line');
    same('11KB-11032', $article['selected']['value']);
    $records = array_column($mapping['documentRecords'], null, 'fileName');
    same(['SD20261122', 'found', '2026-11-16', 'found'], [$records['04021-инвойс.pdf']['number']['value'], $records['04021-инвойс.pdf']['number']['status'], $records['04021-инвойс.pdf']['date']['value'], $records['04021-инвойс.pdf']['date']['status']]);
    // The CMR record points into the invoice: the label of another document is not accepted.
    same(['default', 'other_document'], [$records['02016-СМР.pdf']['number']['status'], $records['02016-СМР.pdf']['number']['reason']]);
});

test('a block cut from a large file keeps the file page number: the only page 5 is found by «p5» and by «p1»', function (): void {
    $ocr = ['documents' => [['documentId' => 'a', 'fileName' => '111 Прибывшие документы.pdf, стр. 5', 'documentCode' => '04021', 'documentName' => 'Инвойс', 'status' => 'recognized',
        'pages' => [['page' => 5, 'text' => "Invoice 2100022829
| 1 | Electronic Cash Register | 2 | 290.00 |"]]]]];
    $verifier = new QuoteVerifier($ocr);
    same([true, 5, false], [($exact = $verifier->verifyAt(DocumentLines::parse('d1.p5.L2'), 'Electronic Cash Register'))['verified'], $exact['page'], $exact['pageCorrected']]);
    same([true, 5, 'd1.p5.L2', true], [($slip = $verifier->verifyAt(DocumentLines::parse('d1.p1.L2'), 'Electronic Cash Register'))['verified'], $slip['page'], $slip['at'], $slip['pageCorrected']]);
});
