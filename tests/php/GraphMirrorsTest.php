<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

function mirrorItem(array $s, string $graph): array { return (new Customs\Domain\CompactGraphs())->item($s,$graph,null); }

test('graphs 9 and 14 repeat graph 8 and graph 21 repeats graph 18 after autofill', function(): void {
    $s=completeDraftState();
    $consignee=mirrorItem($s,'8');$arrival=mirrorItem($s,'18');
    foreach(['9','14'] as $graph){$item=mirrorItem($s,$graph);same($consignee['value'],$item['value']);same('mirrored',$item['status']);same('8',$item['mirrorOf']);}
    $border=mirrorItem($s,'21');same($arrival['value'],$border['value']);same('18',$border['mirrorOf']);
});

test('a choice or text in graph 8 and 18 flows to the attached mirrors', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'8',null,'TOO GEOFIX, КАЗАХСТАН, АЛМАТЫ');
    same('TOO GEOFIX, КАЗАХСТАН, АЛМАТЫ',mirrorItem($s,'9')['value']);same('TOO GEOFIX, КАЗАХСТАН, АЛМАТЫ',mirrorItem($s,'14')['value']);
    $s=$edits->edit($s,'18',null,'1: 8217 CN');same('1: 8217 CN',mirrorItem($s,'21')['value']);same('mirrored',mirrorItem($s,'21')['status']);
    truth(!isset($s['draft']['graphTexts']['graph/9/_']));
});

test('own text detaches a mirror from its source', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'9',null,'Плательщик отдельно');
    $s=$edits->edit($s,'8',null,'Новый получатель');
    same('Плательщик отдельно',mirrorItem($s,'9')['value']);same(null,mirrorItem($s,'9')['mirrorOf']);
    same('Новый получатель',mirrorItem($s,'14')['value']);
    $s=$edits->edit($s,'21',null,'2: 9999 KZ');$s=$edits->edit($s,'18',null,'1: 8217 CN');
    same('2: 9999 KZ',mirrorItem($s,'21')['value']);
    $s=$edits->edit($s,'14',null,'');$s=$edits->edit($s,'8',null,'Ещё один получатель');
    same('',mirrorItem($s,'14')['value']);same(null,mirrorItem($s,'14')['mirrorOf']);
});

test('an attached mirror with its own document choices is not a conflict', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'8',null,'Получатель');
    $item=mirrorItem($s,'9');truth($item['status']!=='conflict');
    $errors=array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'],fn($e)=>in_array($e['graphId']??null,['9','14','21'],true));
    same([],array_values($errors));
});

test('a mirror reset drops the own text so the graph repeats its source again', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();
    $s=$edits->edit($s,'9',null,'Плательщик отдельно');same(null,mirrorItem($s,'9')['mirrorOf']);
    $s=$edits->mirror($s,'9');truth(!isset($s['draft']['graphTexts']['graph/9/_']));
    same('8',mirrorItem($s,'9')['mirrorOf']);same(mirrorItem($s,'8')['value'],mirrorItem($s,'9')['value']);
    $failed=false;try{$edits->mirror($s,'8');}catch(Customs\Http\ApiError $e){$failed=$e->getMessage()==='Эта графа не повторяет другую графу.';}truth($failed);
});
