<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Export\DeclarationPrint;

/** One goods item with the sums of reference example4: fee 25950, no duty, VAT 16 % of 283427.60. */
function example4PrintState(): array
{
    $s=completeDraftState();$s['calculation']=(new Customs\Domain\Calculator())->calculate($s);
    $s['calculation']['items'][0]['payments']=[
        ['code'=>'1010','base'=>'4325.00','rate'=>null,'amount'=>'25950.00'],
        ['code'=>'2010','base'=>'257477.60','rate'=>'0','amount'=>'0.00'],
        ['code'=>'5060','base'=>'283427.60','rate'=>'16','amount'=>'45348.42'],
    ];
    return $s;
}

function printText(string $html): string { return trim(preg_replace('/\s+/u',' ',html_entity_decode(strip_tags(preg_replace('/<(td|th|div|br)\b/i',' <$1',$html)),ENT_QUOTES,'UTF-8'))); }

test('graph 47 and B follow the printed form rules on example4 sums', function(): void {
    $print=new DeclarationPrint();$model=$print->model(example4PrintState());
    same([['code'=>'1010','base'=>'25950,00','rate'=>'6 МРП','amount'=>'25950,00','method'=>'ИУ'],['code'=>'5060','base'=>'283427,60','rate'=>'16 %','amount'=>'45348,42','method'=>'ИУ']],$model['goods'][0]['payments']);
    same('71298,42',$model['total']);same([],$model['graphB']);
    $main=printText($print->pages($model)[0]);
    foreach(['1010 25950,00 6 МРП 25950,00 ИУ','5060 283427,60 16 % 45348,42 ИУ','Всего: 71298,42','Общая сумма, подлежащая уплате (взысканию) или возврату: 71298,42 KZT'] as $expected)truth(str_contains($main,$expected),$expected);
    truth(!str_contains($main,'2010'),'no zero 2010 row');
});

test('graph B lists the confirmed payment documents with 398, date and number; none without payment facts', function(): void {
    $s=example4PrintState();$print=new DeclarationPrint();
    $s['draft']['declaration']['paymentFactsAvailable']=true;
    $s['draft']['payments']=[
        ['id'=>'payment-1','code'=>'1010','amount'=>'25950','source'=>'payment_order','documentNumber'=>'ПП-1187','date'=>'2026-12-10'],
        ['id'=>'payment-2','code'=>'2010','amount'=>'40000','source'=>'payment_order','documentNumber'=>'ПП-1188','date'=>'2026-12-10'],
    ];
    $model=$print->model($s);
    same([['code'=>'1010','amount'=>'25950,00','currency'=>'398','date'=>'10.12.2026','document'=>'ПП-1187'],['code'=>'2010','amount'=>'40000,00','currency'=>'398','date'=>'10.12.2026','document'=>'ПП-1188']],$model['graphB']);
    same('71298,42',$model['total']);
    $main=printText($print->pages($model)[0]);
    foreach(['1010 25950,00 398 10.12.2026 ПП-1187','2010 40000,00 398 10.12.2026 ПП-1188','Общая сумма, подлежащая уплате (взысканию) или возврату: 71298,42 KZT'] as $expected)truth(str_contains($main,$expected),$expected);
    $s['draft']['declaration']['paymentFactsAvailable']=false;same([],$print->model($s)['graphB']);
});

test('graphs 8 and 9 refer to graph 14 when they repeat the declarant; A, C and D stay empty; graph 54 prints the signatory (7.4)', function(): void {
    $s=example4PrintState();$print=new DeclarationPrint();
    $model=$print->model($s);same('см. графу 14 ДТ',$model['consignee']);same('см. графу 14 ДТ',$model['financial']);
    $s=(new Customs\Domain\GraphEdits())->edit($s,'9',null,'ТОО Плательщик');
    $model=$print->model($s);same('ТОО Плательщик',$model['financial']);same('см. графу 14 ДТ',$model['consignee']);
    $html=$print->pages($model)[0];
    foreach(['A','C','D'] as $label)truth((bool)preg_match('~<div class="lbl">'.preg_quote($label,'~').'</div><div class="val"></div>~u',$html),$label);
});

test('main sheet cuts long text and lists only five documents of graph 44; full text goes to supplementary sheets', function(): void {
    $s=example4PrintState();
    $s=(new Customs\Domain\Draft(new Customs\Domain\Registry()))->edit($s,'goods.description',$s['draft']['goods'][0]['id'],str_repeat('Длинное описание товара; ',80).'КОНЕЦ_ОПИСАНИЯ');
    $template=$s['draft']['documents'][0];
    for($i=1;$i<=6;$i++)$s['draft']['documents'][]=[...$template,'id'=>'doc-extra-'.$i,'number'=>'NUMBER-LONG-000'.$i,'goodsIds'=>[]];
    $print=new DeclarationPrint();$model=$print->model($s);$pages=$print->pages($model);
    $main=printText($pages[0]);
    truth(!str_contains($main,'КОНЕЦ_ОПИСАНИЯ'));truth(str_contains($main,'…'));
    truth(str_contains($main,'NUMBER-LONG-0001'));truth(!str_contains($main,'NUMBER-LONG-0004'));
    truth(str_contains(printText($pages[count($pages)-1]),'КОНЕЦ_ОПИСАНИЯ'));
    truth(str_contains(printText($pages[count($pages)-3]),'NUMBER-LONG-0006'));
    same(8,count($model['goods'][0]['documents']));
});

test('extra sheets hold three goods each and are numbered against the sheet count', function(): void {
    $s=completeDraftState(5);$s['calculation']=(new Customs\Domain\Calculator())->calculate($s);
    $print=new DeclarationPrint();$pages=$print->pages($print->model($s));
    same(3+4,count($pages));truth(str_contains(printText($pages[1]),'3 Формы 2 / 3'));truth(str_contains(printText($pages[2]),'3 Формы 3 / 3'));
    truth(str_contains(printText($pages[0]),'3 Формы 1 3'));
    foreach(array_slice($pages,3) as $page)truth(str_contains(printText($page),'Рег. номер'));
    truth(str_contains(printText($pages[3]),'Графа - 18'));truth(str_contains(printText($pages[3]),'Графа - 21'));
});

test('print requires the current consistent calculation', function(): void {
    $print=new DeclarationPrint();$s=completeDraftState();
    try{$print->model($s);truth(false,'no calculation');}catch(Customs\Http\ApiError $e){same('CALC_STALE',$e->errorCode);same(409,$e->status);}
    $s['calculation']=(new Customs\Domain\Calculator())->calculate($s);$s['dataRevision']++;
    try{$print->model($s);truth(false,'stale');}catch(Customs\Http\ApiError $e){same('CALC_STALE',$e->errorCode);same(409,$e->status);}
});

test('PDF has the main sheet on one page, the watermark and supplementary pages', function(): void {
    $s=example4PrintState();
    $bytes=(new DeclarationPrint())->render($s,sys_get_temp_dir().'/customs-print-test-'.bin2hex(random_bytes(6)));
    truth(str_starts_with($bytes,'%PDF'));
    $pdf=(new Smalot\PdfParser\Parser())->parseContent($bytes);$pages=$pdf->getPages();
    same(5,count($pages));
    $first=$pages[0]->getText();
    foreach(['ДЕКЛАРАЦИЯ НА ТОВАРЫ','ПРОЕКТ','71298,42'] as $expected)truth(mb_stripos($first,$expected)!==false,$expected);
    truth(mb_stripos($pages[1]->getText(),'Транспортная информация')!==false);
});

test('graph 16 falls back to the single origin of the goods, or «РАЗНЫЕ» for mixed origins', function(): void {
    $s=completeDraftState(2);$s['calculation']=(new Customs\Domain\Calculator())->calculate($s);$s['draft']['declaration']['originCountry']=null;
    $print=new DeclarationPrint();same('КИТАЙ',$print->model($s)['originCountry']);
    $s['draft']['goods'][1]['originCountry']='DE';same('РАЗНЫЕ',$print->model($s)['originCountry']);
});

test('graph 6 prints the single place count of the declaration, without package groups', function(): void {
    $s=example4PrintState();
    same(34,$s['draft']['declaration']['packageCount']);truth(array_filter($s['draft']['packages']??[],fn(array $r):bool=>!isset($r['goodsId']))===[],'No groups');
    $print=new DeclarationPrint();$model=$print->model($s);
    same('34',$model['packageCount']);
    truth(str_contains(printText($print->pages($model)[0]),'6 Всего мест 34'),'Graph 6 box shows 34');
});
