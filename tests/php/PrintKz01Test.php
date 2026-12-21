<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Export\DeclarationPrint;

// dt40-prod-conformance 8.4–8.5: the print form on the KZ01 data of the prod examples (EX-xx-01 «контроль печати»).
function kz01Print(): array
{
    $s = completeDraftState(); $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $print = new DeclarationPrint(); $model = $print->model([...$s, 'calculation' => [...$calculation, 'consistent' => true]]);
    return [$model, $print->pages($model)[0]];
}

test('EX-12-01, EX-45, EX-46: graph 12 and 45 are 17065348,27 KZT, graph 46 is 37454,40 USD', function (): void {
    [$m] = kz01Print();
    same('17065348,27', $m['customsValue']);
    same(['17065348,27', '37454,40'], [$m['goods'][0]['customsValue'], $m['goods'][0]['statisticalValue']]);
});

test('EX-47-01: graph 47 is 1010 25950,00 · 2010 853267,41 · 5060 2871130,51 with bases, rates and ИУ', function (): void {
    [$m] = kz01Print();
    same([
        ['1010', '25950,00', '6 МРП', '25950,00', 'ИУ'],
        ['2010', '17065348,27', '5 %', '853267,41', 'ИУ'],
        ['5060', '17944565,68', '16 %', '2871130,51', 'ИУ'],
    ], array_map(fn($p) => [$p['code'], $p['base'], $p['rate'], $p['amount'], $p['method']], $m['goods'][0]['payments']));
});

test('EX-03-01, EX-05-01, EX-32-01: graph 3 «1/1», graph 5 and graph 32 are 1', function (): void {
    [$m, $html] = kz01Print();
    same([1, 1, 1], [$m['sheetCount'], $m['goodsCount'], $m['goods'][0]['ordinal']]);
    truth((bool)preg_match('~<div class="lbl">5 Всего т-ов</div><div class="val">1</div>~u', $html));
});

test('EX-10-01, 13-01, 27-01, 28-01, 49-01, 50-01, 51-01, 52-01, 53-01: omitted graphs print empty cells', function (): void {
    [$m, $html] = kz01Print();
    same('', $m['warehouse']);
    foreach (['10 Ст.перв.назн', '27 Место погрузки/разгрузки', '28 Финансовые и банковские сведения', '49 Реквизиты склада', '51 Предполагаемые органы (и страна) транзита', '52 Гарантия недействительна для', '53 Орган (и страна) назначения'] as $label)
        truth((bool)preg_match('~<div class="lbl">'.preg_quote($label, '~').'</div><div class="val"></div>~u', $html), $label);
});

test('KZ01 header and deal graphs print as the prod examples', function (): void {
    [$m] = kz01Print();
    same(['ИМ', '40', 'ЭД'], $m['kind']);                                       // EX-01-01
    same(['см. графу 14 ДТ', 'см. графу 14 ДТ'], [$m['consignee'], $m['financial']]); // EX-08-01, EX-09-01
    same(['КИТАЙ', 'CN', 'КИТАЙ'], [$m['dispatchCountry'], $m['dispatchCode'], $m['originCountry']]); // EX-15-01, EX-16-01
    same(['КАЗАХСТАН', 'KZ'], [$m['destinationCountry'], $m['destinationCode']]); // EX-17-01
    same('0', $m['container']);                                                  // EX-19-01
    same(['2915310000', 'CN', '27860,000', '24480,000', '37454,40', '1'], [$m['goods'][0]['commodityCode'], $m['goods'][0]['origin'], $m['goods'][0]['grossMass'], $m['goods'][0]['netMass'], $m['goods'][0]['invoiceValue'], $m['goods'][0]['mos']]); // EX-33, 34, 35, 42, 43
    same(['', ''], [$m['goods'][0]['quota'], $m['goods'][0]['previousDocuments']]); // EX-39-01, EX-40-01
    same('', $m['deferment']);                                                   // EX-B-01: 48 empty
});

test('EX-44-01: graph 44 prints one record per line «03011/1 000-ЕА ОТ 08.04.2025»', function (): void {
    $s = completeDraftState(); $s['confirmed'] = $s['artifactSet'] = null;
    $s['draft']['documents'][1] = array_replace($s['draft']['documents'][1], ['number' => '000-ЕА', 'date' => '2025-04-08', 'presentationCode' => '1']);
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $print = new DeclarationPrint(); $model = $print->model([...$s, 'calculation' => [...$calculation, 'consistent' => true]]);
    same('03011/1 000-ЕА ОТ 08.04.2025', DeclarationPrint::documentLine($model['goods'][0]['documents'][1]));
    same(true, str_contains(implode('', $print->pages($model)), '<td>03011/1 000-ЕА ОТ 08.04.2025</td>'));
});
