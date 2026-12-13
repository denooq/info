<?php
declare(strict_types=1);

use Customs\FieldMapping\ResponseParser;

test('parser accepts a correct response and repairs numeric graphId, numeric values and string line numbers', function (): void {
    $parsed = (new ResponseParser())->parse([
        'goodsLines' => [['line' => '1', 'description' => 'Travel reducer', 'documentCode' => '04021', 'fileName' => '04021-ИНВОЙС.pdf', 'page' => 1, 'quote' => '| 1 | 3222329874 | Travel reducer']],
        'documentRecords' => [['fileName' => '02016-СМР.pdf', 'number' => 'SD20260995', 'numberQuote' => '№:SD20260995', 'date' => '2026-10-28', 'dateQuote' => '编制日期 2026-10-28', 'page' => 1]],
        'candidates' => [
            ['graphId' => 2, 'field' => 'party.name', 'line' => null, 'value' => 'Shandong Xilong Machinery', 'normalized' => null, 'documentCode' => '02016', 'fileName' => '02016-СМР.pdf', 'page' => 1, 'quote' => 'Наименование 名称 Shandong Xilong Machinery'],
            ['graphId' => '35', 'field' => 'goods.grossMass', 'line' => '1', 'value' => 108, 'normalized' => 108.0, 'documentCode' => '02016', 'fileName' => '02016-СМР.pdf', 'page' => '1', 'quote' => '108 KGS'],
        ],
    ]);
    same([], $parsed['malformed']);
    same(1, $parsed['goodsLines'][0]['line']);
    same('2', $parsed['candidates'][0]['graphId']);
    same(['108', '108', 1, 1], [$parsed['candidates'][1]['value'], $parsed['candidates'][1]['normalized'], $parsed['candidates'][1]['line'], $parsed['candidates'][1]['page']]);
    same('SD20260995', $parsed['documentRecords'][0]['number']);
});

test('parser drops incomplete candidates one by one and keeps the rest', function (): void {
    $parsed = (new ResponseParser())->parse(['candidates' => [
        ['graphId' => '22', 'field' => 'declaration.invoiceCurrency', 'value' => 'CNY', 'documentCode' => '04021', 'quote' => 'UNIT PRICE (CNY)'],
        ['graphId' => '22', 'field' => 'declaration.invoiceTotal', 'value' => '33920', 'documentCode' => '04021'],
        ['field' => 'party.name', 'value' => 'X', 'documentCode' => '04021', 'quote' => 'X'],
        ['graphId' => '8', 'field' => 'party.name', 'value' => 'GEOFIX LLP', 'quote' => 'TO:GEOFIX LLP'],
        ['graphId' => '35', 'field' => 'goods.grossMass', 'line' => 'first', 'value' => '108', 'documentCode' => '02016', 'quote' => '108 KGS'],
        'garbage',
    ]]);
    same(1, count($parsed['candidates']));
    same('CNY', $parsed['candidates'][0]['value']);
    same(['missing_quote', 'missing_graphId', 'missing_document', 'invalid_line', 'not_an_object'], array_column($parsed['malformed'], 'reason'));
    same([], $parsed['goodsLines']);
});

test('parser rejects a response without any result section', function (): void {
    errorCode('INVALID_MODEL_RESPONSE', fn() => (new ResponseParser())->parse(['answer' => 'I could not find anything']));
    errorCode('INVALID_MODEL_RESPONSE', fn() => (new ResponseParser())->parse(['candidates' => 'none']));
});

test('parser keeps the transport leg of a document record and turns anything unexpected into unknown', function (): void {
    $parsed = (new ResponseParser())->parse(['documentRecords' => [
        ['fileName' => 'a.pdf', 'transportLeg' => 'first'],
        ['fileName' => 'b.pdf', 'transportLeg' => 'LAST'],
        ['fileName' => 'c.pdf', 'transportLeg' => 'unknown'],
        ['fileName' => 'd.pdf', 'transportLeg' => 'middle'],
        ['fileName' => 'e.pdf'],
    ]]);
    same(['first', 'last', 'unknown', 'unknown', null], array_column($parsed['documentRecords'], 'transportLeg'));
});
