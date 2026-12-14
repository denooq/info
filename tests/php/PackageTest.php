<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Storage\SessionMigration;

test('graph 6 accepts 0 for bulk cargo and requires a value',function():void {
    $review=new Customs\Domain\ReviewValidator();
    $s=completeDraftState();$s['draft']['declaration']['packageCount']=0;
    same([],array_values(array_filter($review->validate($s)['errors'],fn($e)=>$e['graphId']==='6'&&$e['severity']==='blocking')));
    $s=(new Customs\Domain\Draft(new Customs\Domain\Registry()))->edit($s,'declaration.packageCount',null,'0');
    same(0,$s['draft']['declaration']['packageCount']);
    $s['draft']['declaration']['packageCount']=null;
    truth(in_array('PACKAGE_REQUIRED',array_column($review->validate($s)['errors'],'code'),true));
    // A package row of graph 31 belongs to a goods item and a kind; a free-standing group of places is refused.
    errorCode('PACKAGE_TARGET',fn()=>(new Customs\Domain\Entities(new Customs\Domain\Registry()))->change($s,['scope'=>'package','action'=>'add','label'=>'Паллеты','quantity'=>2]));
});

function packageGroupsDraft(array $goodsLinks, array $groups): array
{
    $draft=completeDraftState(count($goodsLinks))['draft'];
    $draft['packages']=$groups;$draft['declaration']['shipmentPackageIds']=array_column($groups,'id');$draft['declaration']['packageCount']=null;
    $draft['fieldStates']['declaration/_/packageCount']=Customs\Domain\DeclarationDate::meta('rule');
    foreach($goodsLinks as $i=>$links){$draft['goods'][$i]['packageIds']=$links;$draft['goods'][$i]['packageQuantity']=null;unset($draft['fieldStates']['goods/'.$draft['goods'][$i]['id'].'/packageQuantity']);}
    return $draft;
}

test('migration: the "Места поставки" group of the only goods item becomes graph 6 and its graph 31 places',function():void {
    $draft=SessionMigration::withoutPackageGroups(packageGroupsDraft([['package-recognized-count']],[['id'=>'package-recognized-count','label'=>'Места поставки','quantity'=>34,'kind'=>null,'_fromCount'=>true]]));
    same(34,$draft['declaration']['packageCount']);same(34,$draft['goods'][0]['packageQuantity']);
    truth(($draft['packages']??[])===[]&&!array_key_exists('shipmentPackageIds',$draft['declaration'])&&!array_key_exists('packageIds',$draft['goods'][0]),'Groups are gone');
    same($draft,SessionMigration::withoutPackageGroups($draft));
});

test('migration: a group shared by two goods is counted once, at the first goods item',function():void {
    $draft=SessionMigration::withoutPackageGroups(packageGroupsDraft([['p1','p2'],['p1']],[['id'=>'p1','label'=>'Паллеты','quantity'=>10,'kind'=>'PX'],['id'=>'p2','label'=>'Коробки','quantity'=>3,'kind'=>'CT']]));
    same(13,$draft['declaration']['packageCount']);same([13,0],array_column($draft['goods'],'packageQuantity'));
    same('manual',$draft['fieldStates']['declaration/_/packageCount']['status']);
});

test('graph 6 takes the pallets of the CMR before the boxes of the packing list',function():void {
    $ocr=['documents'=>[
        ['documentId'=>'cmr','documentCode'=>'02015','fileName'=>'cmr.pdf','status'=>'recognized','pages'=>[['page'=>1,'text'=>'Количество мест: 10 паллет']]],
        ['documentId'=>'pl','documentCode'=>'04131','fileName'=>'pl.pdf','status'=>'recognized','pages'=>[['page'=>1,'text'=>'Total: 500 cartons']]],
    ]];
    $json=['candidates'=>[
        ['graphId'=>'6','field'=>'declaration.packageCount','value'=>'500','documentCode'=>'04131','fileName'=>'pl.pdf','page'=>1,'quote'=>'Total: 500 cartons'],
        ['graphId'=>'6','field'=>'declaration.packageCount','value'=>'10','documentCode'=>'02015','fileName'=>'cmr.pdf','page'=>1,'quote'=>'Количество мест: 10 паллет'],
    ]];
    $mapping=(new Customs\FieldMapping\MappingAssembler())->assemble($ocr,(new Customs\FieldMapping\ResponseParser())->parse($json),'2026-12-13');
    $graph6=array_values(array_filter($mapping['fields'],fn($f)=>$f['graphId']==='6'))[0];
    same(['10','02015'],[$graph6['selected']['value'],$graph6['selected']['documentCode']]);
});

test('PACKAGE_MISMATCH warns when graph 6 differs from the goods places or another document, without blocking',function():void {
    $s=completeDraftState(2);$s['draft']['declaration']['packageCount']=10;$s['draft']['goods'][0]['packageQuantity']=6;$s['draft']['goods'][1]['packageQuantity']=5;
    $s['evidence']['e1']=['documentName'=>'04131-упаковочный.pdf','quote'=>'Total 500 cartons'];
    $s['candidates']['c1']=['id'=>'c1','address'=>'declaration/_/packageCount','value'=>500,'valid'=>true,'evidenceIds'=>['e1']];
    $r=(new Customs\Domain\ReviewValidator())->validate($s);
    $mismatch=array_values(array_filter($r['errors'],fn($e)=>$e['code']==='PACKAGE_MISMATCH'));
    same(2,count($mismatch));same(['warning','warning'],array_column($mismatch,'severity'));
    truth(str_contains($mismatch[0]['message'],'6 + 5 = 11'),$mismatch[0]['message']);truth(str_contains($mismatch[1]['message'],'04131-упаковочный.pdf'),$mismatch[1]['message']);
    $s['draft']['goods'][1]['packageQuantity']=4;unset($s['candidates']['c1']);
    same([],array_values(array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'],fn($e)=>$e['code']==='PACKAGE_MISMATCH')));
});

test('graph 31 blocks the calculation without a packaging kind or with a ticked kind without rows',function():void {
    $review=new Customs\Domain\ReviewValidator();$model=new Customs\Domain\Draft(new Customs\Domain\Registry());
    $codes=fn(array $s):array=>array_column(array_filter($review->validate($s)['errors'],fn($e)=>$e['address']==='goods/goods-1/packageKinds'&&$e['severity']==='blocking'),'code');
    $s=completeDraftState();
    same([],$codes($s));
    $s=$model->edit($s,'goods.packageKinds','goods-1',[]);
    same(['PACKAGE_KIND_REQUIRED'],$codes($s));
    $s=$model->edit($s,'goods.packageKinds','goods-1',['package','tara']);
    same(['PACKAGE_KIND_EMPTY'],array_values(array_unique($codes($s))));
    truth(str_contains(implode(' ',array_column($review->validate($s)['errors'],'message')),'«Тара»: добавьте упаковку'));
    $s=$model->edit($s,'goods.packageKinds','goods-1',['none']);
    same([],$codes($s));
});

test('migration: an older session gets the kinds of its package rows, or «Без упаковки» without rows',function():void {
    $draft=completeDraftState(2)['draft'];
    $draft['packages']=[['id'=>'package-a','goodsId'=>'goods-1','kind'=>'pallet','code'=>'PX','quantity'=>1,'sourceName'=>'PALLET']];
    foreach($draft['goods'] as &$g){$g['_packagesSeeded']=true;$g['packageKinds']=[];$g['noPackage']=null;}unset($g);
    foreach(['goods-1','goods-2'] as $id)unset($draft['fieldStates']['goods/'.$id.'/packageKinds']);
    $draft=SessionMigration::withPackageKinds($draft);
    same(['pallet'],$draft['goods'][0]['packageKinds']);same(false,$draft['goods'][0]['noPackage']);
    same([],$draft['goods'][1]['packageKinds']);same(true,$draft['goods'][1]['noPackage']);
    same($draft,SessionMigration::withPackageKinds($draft));
});
