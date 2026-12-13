<?php
declare(strict_types=1);
test('graph projection preserves unknown zero false and derived stages without flattening goods',function():void {
    $draft=(new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty(strtotime('2026-11-23T12:00:00Z'));
    $draft['goods'][0]['grossMass']='0';$draft['declaration']['container']=false;
    $state=['draft'=>$draft,'dataRevision'=>8,'calculation'=>null];
    $projection=(new Customs\Domain\GraphProjection())->project($state);$graphs=array_column($projection['graphs'],null,'id');
    same(57,count($graphs));same('0',$graphs['35']['entries'][0]['value']);same(false,$graphs['19']['entries'][0]['value']);
    same('pending_calculation',$graphs['45']['entries'][0]['status']);same('not_applicable',$graphs['40']['status']);
    $preference=array_values(array_filter($graphs['36']['entries'],fn($e)=>$e['fieldId']==='goods.hasPreference'))[0];same(false,$preference['value']);same('profile',$preference['status']);
    same('KZ',$graphs['17a']['entries'][0]['value']);same(['code'=>'KZ','name'=>'КАЗАХСТАН'],$graphs['17']['displayValue']);same(['code'=>'KZ','name'=>'КАЗАХСТАН'],$graphs['17a']['displayValue']);
    $draft['declaration']['dispatchCountry']='CN';$state['draft']=$draft;$graphs=array_column((new Customs\Domain\GraphProjection())->project($state)['graphs'],null,'id');$china=(new Customs\Domain\Classifiers())->country('CN')['name'];
    same(['code'=>'CN','name'=>$china],$graphs['15']['displayValue']);same(['code'=>'CN','name'=>$china],$graphs['15a']['displayValue']);
    $draft['declaration']['dispatchCountry']='US';$state['draft']=$draft;$graphs=array_column((new Customs\Domain\GraphProjection())->project($state)['graphs'],null,'id');$usa=(new Customs\Domain\Classifiers())->country('US')['name'];
    same(['code'=>'US','name'=>$usa],$graphs['15']['displayValue']);same(['code'=>'US','name'=>$usa],$graphs['15a']['displayValue']);
    $draft['goods'][]=['id'=>'goods-2',...(new Customs\Domain\Draft(new Customs\Domain\Registry()))->row('goods'),'grossMass'=>'12'];$state['draft']=$draft;
    $graphs=array_column((new Customs\Domain\GraphProjection())->project($state)['graphs'],null,'id');$gross=array_values(array_filter($graphs['35']['entries'],fn($e)=>$e['fieldId']==='goods.grossMass'));same(2,count($gross));same('12',$gross[1]['value']);
});
test('graph 6 is one number: a single goods item follows it in graph 31 until the user edits the goods places',function():void {
    $registry=new Customs\Domain\Registry();$draft=(new Customs\Domain\Draft($registry))->empty();
    $draft['declaration']['packageCount']=34;
    $draft=Customs\Domain\GraphDefaults::apply($draft);same(34,$draft['declaration']['packageCount']);same(34,$draft['goods'][0]['packageQuantity']);same('linked',$draft['fieldStates']['goods/goods-1/packageQuantity']['status']);
    $draft['declaration']['packageCount']=35;$draft=Customs\Domain\GraphDefaults::apply($draft);same(35,$draft['goods'][0]['packageQuantity']);
    $draft['goods'][0]['packageQuantity']=30;$draft['fieldStates']['goods/goods-1/packageQuantity']=Customs\Domain\DeclarationDate::meta('manual');$state=['draft'=>$draft];
    $state['draft']['declaration']['packageCount']=36;$state['draft']=Customs\Domain\GraphDefaults::apply($state['draft']);same(30,$state['draft']['goods'][0]['packageQuantity']);
    same([],$state['draft']['packages'],'No package rows without a package name in the documents');
});
test('graph 36 defaults only an untouched ordinary product to no preference and preserves confirmed preferences',function():void {
    $registry=new Customs\Domain\Registry();$draft=(new Customs\Domain\Draft($registry))->empty();$goodsId=$draft['goods'][0]['id'];$draft=Customs\Domain\GraphDefaults::apply($draft);
    same(false,$draft['goods'][0]['hasPreference']);foreach(\Customs\Domain\GraphDefaults::PLAIN_PREFERENCE as $key=>$code)same($code,$draft['goods'][0][$key]);same('profile',$draft['fieldStates']['goods/'.$goodsId.'/hasPreference']['status']);
    $draft['goods'][0]['hasPreference']=true;$draft['goods'][0]['preferenceDuty']='ОО';$draft['fieldStates']['goods/'.$goodsId.'/hasPreference']=['status'=>'manual','candidateId'=>null,'evidenceIds'=>[]];
    $next=Customs\Domain\GraphDefaults::apply($draft);same(true,$next['goods'][0]['hasPreference']);same('ОО',$next['goods'][0]['preferenceDuty']);
    $draft=(new Customs\Domain\Draft($registry))->empty();$draft['goods'][0]['commodityCode']='3004900000';$next=Customs\Domain\GraphDefaults::apply($draft);same(null,$next['goods'][0]['hasPreference']);
});

test('graph 33 with a code, no restrictions and the default IP sign is not missing',function():void {
    $draft=(new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty(strtotime('2026-12-03T12:00:00Z'));
    $draft['goods'][0]['commodityCode']='8483405900';
    $graphs=array_column((new Customs\Domain\GraphProjection())->project(['draft'=>$draft,'dataRevision'=>1,'calculation'=>null])['graphs'],null,'id');
    same('N',array_values(array_filter($graphs['33']['entries'],fn($e)=>$e['fieldId']==='goods.intellectualPropertyCode'))[0]['value']);
    truth($graphs['33']['status']!=='missing','Graph 33 status: '.$graphs['33']['status']);
    $draft['goods'][0]['commodityCode']=null;
    same('missing',array_column((new Customs\Domain\GraphProjection())->project(['draft'=>$draft,'dataRevision'=>1,'calculation'=>null])['graphs'],null,'id')['33']['status']);
});
