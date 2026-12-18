<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

function mirrorItem(array $s, string $graph): array { return (new Customs\Domain\CompactGraphs())->item($s,$graph,null); }

test('graph 14 repeats graph 8 and graph 21 repeats graph 18 after autofill; graph 9 has its own party', function(): void {
    $s=completeDraftState();
    $consignee=mirrorItem($s,'8');$arrival=mirrorItem($s,'18');
    $item=mirrorItem($s,'14');same($consignee['value'],$item['value']);same('mirrored',$item['status']);same('8',$item['mirrorOf']);
    same(null,mirrorItem($s,'9')['mirrorOf']);truth(!isset(Customs\Domain\CompactGraphs::MIRRORS['9']));
    $border=mirrorItem($s,'21');same($arrival['value'],$border['value']);same('18',$border['mirrorOf']);
});

test('a choice or text in graph 8 and 18 flows to the attached mirrors', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'8',null,'TOO GEOFIX, КАЗАХСТАН, АЛМАТЫ');
    truth(mirrorItem($s,'9')['value']!=='TOO GEOFIX, КАЗАХСТАН, АЛМАТЫ');same('TOO GEOFIX, КАЗАХСТАН, АЛМАТЫ',mirrorItem($s,'14')['value']);
    $s=$edits->edit($s,'18',null,'8217, CN');same('1:8217, CN',mirrorItem($s,'21')['value']);same('mirrored',mirrorItem($s,'21')['status']);
    truth(!isset($s['draft']['graphTexts']['graph/9/_']));
});

test('own text detaches a mirror from its source', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'9',null,'Плательщик отдельно');
    $s=$edits->edit($s,'8',null,'Новый получатель');
    same('Плательщик отдельно',mirrorItem($s,'9')['value']);same(null,mirrorItem($s,'9')['mirrorOf']);
    same('Новый получатель',mirrorItem($s,'14')['value']);
    $s=$edits->edit($s,'21',null,'9999, KZ');$s=$edits->edit($s,'18',null,'8217, CN');
    same('1:9999, KZ',mirrorItem($s,'21')['value']);
    $s=$edits->edit($s,'14',null,'');$s=$edits->edit($s,'8',null,'Ещё один получатель');
    same('',mirrorItem($s,'14')['value']);same(null,mirrorItem($s,'14')['mirrorOf']);
});

test('an attached mirror with its own document choices is not a conflict', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'8',null,'Получатель');
    $item=mirrorItem($s,'14');truth($item['status']!=='conflict');
    $errors=array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'],fn($e)=>in_array($e['graphId']??null,['9','14','21'],true));
    same([],array_values($errors));
});

test('a mirror reset drops the own text so the graph repeats its source again', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'14',null,'Декларант отдельно');same(null,mirrorItem($s,'14')['mirrorOf']);
    $s=$edits->mirror($s,'14');truth(!isset($s['draft']['graphTexts']['graph/14/_']));
    same('8',mirrorItem($s,'14')['mirrorOf']);same(mirrorItem($s,'8')['value'],mirrorItem($s,'14')['value']);
    $failed=false;try{$edits->mirror($s,'9');}catch(Customs\Http\ApiError $e){$failed=$e->getMessage()==='Эта графа не повторяет другую графу.';}truth($failed);
});

test('graphs 8 and 9 equal to graph 14 refer to it: projection flag, print and XML EqualIndicator', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'8',null,'TOO GEOFIX, KZ, 040340007232');
    $s=$edits->edit($s,'9',null,'  too geofix,  KZ, 040340007232 ');
    truth(mirrorItem($s,'8')['sameAs14']);truth(mirrorItem($s,'9')['sameAs14']);
    same(['8','9'],(new Customs\Domain\CompactGraphs())->sameAs14($s));
    $s=$edits->edit($s,'9',null,'Другой плательщик');
    truth(!mirrorItem($s,'9')['sameAs14']);same(['8'],(new Customs\Domain\CompactGraphs())->sameAs14($s));
});

test('a saved session where graph 9 repeated graph 8 keeps that text as its own, once', function(): void {
    $s=completeDraftState();
    foreach($s['draft']['parties'] as &$p)if($p['role']==='financial')foreach(['name','briefName','country','region','city','street','postalCode','taxId','identifierKind'] as $k)$p[$k]=null;unset($p);
    unset($s['draft']['graphTexts']['graph/9/_'],$s['draft']['graph9Own']);
    $consignee=mirrorItem($s,'8')['value'];
    $m=Customs\Storage\SessionMigration::withOwnGraph9($s);
    same($consignee,$m['draft']['graphTexts']['graph/9/_']['value']);same($consignee,mirrorItem($m,'9')['value']);truth($m['draft']['graph9Own']);
    $m['draft']['graphTexts']['graph/9/_']['value']='Изменено';
    same('Изменено',Customs\Storage\SessionMigration::withOwnGraph9($m)['draft']['graphTexts']['graph/9/_']['value']);
    $new=Customs\Storage\SessionMigration::withOwnGraph9($s,true);truth(!isset($new['draft']['graphTexts']['graph/9/_']));
});
