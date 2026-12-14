<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

test('graph edits persist one manual text and invalid numeric input cannot reuse its old value', function(): void {
    $s=completeDraftState();$edits=new Customs\Domain\GraphEdits();$s=$edits->edit($s,'2',null,'Отправитель, полный адрес');
    same('Отправитель, полный адрес',(new Customs\Domain\CompactGraphs())->item($s,'2',null)['value']);
    $model=new Customs\Domain\Draft(new Customs\Domain\Registry());$old=$s['draft']['goods'][0]['netMass'];
    $s=$model->edit($s,'goods.netMass','goods-1','не число');same($old,$s['draft']['goods'][0]['netMass']);
    same('не число',(new Customs\Domain\CompactGraphs())->item($s,'38','goods-1')['inputs'][0]['value']);
    truth(!(new Customs\Domain\ReviewValidator())->validate($s)['valid']);
    errorCode('DECLARATION_INVALID',fn()=>(new Customs\Domain\Calculator())->calculate($s,false));
    $s=$model->edit($s,'goods.netMass','goods-1','123');truth(($s['draft']['invalidInputs']??[])===[]);
    errorCode('GRAPH_ENTITY',fn()=>$edits->edit($s,'44','other-goods','Товар'));
});

test('graph changes use the existing atomic revision guard', function(): void {
    $store=sessionFixture();$created=$store->create();$id=$created['state']['id'];$revision=$created['state']['dataRevision'];
    $next=$store->mutate($id,$revision,fn($s)=>(new Customs\Domain\GraphEdits())->edit($s,'2',null,'Первый текст'));
    same($revision+1,$next['dataRevision']);
    errorCode('REVISION_CONFLICT',fn()=>$store->mutate($id,$revision,fn($s)=>(new Customs\Domain\GraphEdits())->edit($s,'8',null,'Устаревший ответ')));
    $again=$store->read($id);same('Первый текст',$again['draft']['graphTexts']['graph/2/_']['value']);
    same($next['dataRevision'],$again['dataRevision']);
});

test('choosing the packaging kinds of graph 31 keeps the rows of the ticked kinds and drops the others', function(): void {
    $s=completeDraftState();$g=&$s['draft']['goods'][0];$g['packageKind']='CARTONS';$g['packageQuantity']=3;$g['palletKind']='PALLET';$g['palletQuantity']=1;unset($g);
    $s['draft']=Customs\Domain\GraphDefaults::apply($s['draft']);
    same(['package','pallet'],$s['draft']['goods'][0]['packageKinds']);
    $model=new Customs\Domain\Draft(new Customs\Domain\Registry());
    $pallet=Customs\Domain\Graph31::packages($s['draft'],'goods-1','pallet')[0]['id'];
    $s=$model->edit($s,'goods.packageKinds','goods-1',['tara','package']);
    same(['package','tara'],$s['draft']['goods'][0]['packageKinds']);
    same(['package'],array_column(Customs\Domain\Graph31::packages($s['draft'],'goods-1'),'kind'),'The pallet row is gone');
    truth(!isset($s['draft']['fieldStates']['package/'.$pallet.'/code']),'Its states are gone');
    same('manual',$s['draft']['fieldStates']['goods/goods-1/packageKinds']['status']);
    $s['draft']=Customs\Domain\GraphDefaults::apply($s['draft']);
    same(['package','tara'],$s['draft']['goods'][0]['packageKinds'],'The defaults keep the choice of the user');
    $s=$model->edit($s,'goods.packageKinds','goods-1',['none']);
    same([],$s['draft']['goods'][0]['packageKinds']);same(true,$s['draft']['goods'][0]['noPackage']);
    same([],Customs\Domain\Graph31::packages($s['draft'],'goods-1'));
    $s=$model->edit($s,'goods.packageKinds','goods-1',['pallet']);
    same(false,$s['draft']['goods'][0]['noPackage']);same(['pallet'],$s['draft']['goods'][0]['packageKinds']);
    errorCode('FIELD_VALUE',fn()=>$model->edit($s,'goods.packageKinds','goods-1',['none','pallet']));
    errorCode('FIELD_VALUE',fn()=>$model->edit($s,'goods.packageKinds','goods-1',['box']));
});
