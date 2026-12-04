<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

test('compact readiness accepts a full free text without hidden address details and warns about graph 8', function(): void {
    $s=completeDraftState(2);$edit=new Customs\Domain\GraphEdits();$s=$edit->edit($s,'2',null,'Отправитель и полный адрес в свободной форме');
    foreach($s['draft']['parties'] as &$party)if($party['role']==='consignor')foreach(['name','briefName','country','region','city','street','postalCode'] as $key)$party[$key]=null;unset($party);
    foreach($s['draft']['goods'] as &$goods)$goods['groupConfirmed']=false;unset($goods);
    $review=new Customs\Domain\ReviewValidator();$r=$review->validate($s);truth($r['valid'],json_encode($r['errors'],JSON_UNESCAPED_UNICODE));
    // Graph 8 is not a calculation input: it is reported as a warning and blocks only the export.
    $s=$edit->edit($s,'8',null,'');$r=$review->validate($s);truth($r['valid']);same(['graph/8/_','warning'],[$r['errors'][0]['address'],$r['errors'][0]['severity']]);same([0,1],[$r['blocking'],$r['warnings']]);
    $review->requireValid($s);errorCode('DECLARATION_INVALID',fn()=>$review->requireComplete($s));
});

test('calculation readiness uses compact texts and retains real method and cost requirements', function(): void {
    $s=completeDraftState();$s=(new Customs\Domain\GraphEdits())->edit($s,'2',null,'Полный отправитель и адрес');
    foreach($s['draft']['parties'] as &$party)if($party['role']==='consignor')foreach(['country','city','street','briefName'] as $key)$party[$key]=null;unset($party);
    $s['draft']['declaration']['feeBase']=null;$s['draft']['goods'][0]['vatRate']=null;
    $v=new Customs\Domain\Validator(new Customs\Domain\Registry());$result=$v->validate($s);truth($result['valid'],json_encode($result['errors'],JSON_UNESCAPED_UNICODE));
    $calc=(new Customs\Domain\Calculator())->calculate($s);same('25950.00',$calc['totals']['fee']);
    $s['draft']['declaration']['methodOneConfirmed']=null;truth(!$v->validate($s)['valid']);
    $s=completeDraftState();$s=(new Customs\Domain\GraphEdits())->edit($s,'8',null,'');(new Customs\Domain\Calculator())->calculate($s);
    $s['draft']['goods'][0]['invoiceValue']=null;
    errorCode('DECLARATION_INVALID',fn()=>(new Customs\Domain\Calculator())->calculate($s));
});

test('review errors lead to declared compact controls for code conflicts places and documentary records', function(): void {
    $s=completeDraftState();$s['draft']['goods'][0]['previousProcedure']=null;$s['draft']['goods'][0]['packageIds']=[];$s['draft']['documents']=[];
    $r=(new Customs\Domain\ReviewValidator())->validate($s);$codes=array_column($r['errors'],'code');
    truth(in_array('REQUIRED',$codes,true));truth(in_array('DOCUMENT_REQUIRED',$codes,true));
    foreach($r['errors'] as $error)truth(isset($error['graphId']));
    truth((bool)array_filter($r['errors'],fn($e)=>$e['address']==='graph/37/goods-1'));
    truth((bool)array_filter($r['errors'],fn($e)=>$e['address']==='goods/goods-1/packageIds'&&$e['graphId']==='6'));
});

test('graph 44 record errors are reported on the record row with the document code', function(): void {
    $s=completeDraftState();
    $record=$s['draft']['documents'][0];
    $s['draft']['documents'][0]['date']=null;$s['draft']['documents'][0]['dateRequired']=true;
    $errors=array_values(array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'],fn($e)=>$e['graphId']==='44'));
    same([['document/'.$record['id'].'/date','DOCUMENT_DATE',$record['kind'].': не указана дата']],array_map(fn($e)=>[$e['address'],$e['code'],$e['message']],$errors));
});

test('an empty graph 54 is a warning that does not block calculation; a missing rate blocks it', function(): void {
    $s=completeDraftState();$s=(new Customs\Domain\GraphEdits())->edit($s,'54',null,'');
    $review=new Customs\Domain\ReviewValidator();$r=$review->validate($s);
    truth($r['valid'],json_encode($r['errors'],JSON_UNESCAPED_UNICODE));
    truth((bool)array_filter($r['errors'],fn($e)=>$e['graphId']==='54'&&$e['severity']==='warning'),json_encode($r['errors'],JSON_UNESCAPED_UNICODE));
    $review->requireValid($s);
    $calc=(new Customs\Domain\Calculator())->calculate($s);same('25950.00',$calc['totals']['fee']);
    $s['calculation']=$calc;$s['confirmed']=$s['artifactSet']=null;
    errorCode('DECLARATION_INVALID',fn()=>(new Customs\Export\Snapshot())->confirm($s,$calc['hash']));
    $s=completeDraftState();$s['draft']['rates']=[];$r=$review->validate($s);
    truth(!$r['valid']);same(['23','blocking'],[$r['errors'][0]['graphId'],$r['errors'][0]['severity']]);
    errorCode('DECLARATION_INVALID',fn()=>$review->requireValid($s));
});

test('every user input the calculation reads is guarded by a blocking review error or a calculation error', function(): void {
    $review=new Customs\Domain\ReviewValidator();$calculation=new Customs\Domain\Validator(new Customs\Domain\Registry());
    $inputs=[
        'goods.invoiceValue'=>fn(&$s)=>$s['draft']['goods'][0]['invoiceValue']=null,
        'goods.grossMass'=>fn(&$s)=>$s['draft']['goods'][0]['grossMass']=null,
        'goods.netMass'=>fn(&$s)=>$s['draft']['goods'][0]['netMass']=null,
        'goods.commodityCode'=>fn(&$s)=>$s['draft']['goods'][0]['commodityCode']=null,
        'goods.originCountry'=>fn(&$s)=>$s['draft']['goods'][0]['originCountry']=null,
        'declaration.invoiceCurrency'=>fn(&$s)=>$s['draft']['declaration']['invoiceCurrency']=null,
        'declaration.shipmentPackageIds'=>fn(&$s)=>$s['draft']['declaration']['shipmentPackageIds']=[],
        'declaration.paymentFactsAvailable'=>fn(&$s)=>$s['draft']['declaration']['paymentFactsAvailable']=null,
        'rates'=>fn(&$s)=>$s['draft']['rates']=[],
    ];
    foreach($inputs as $name=>$clear) {
        $s=completeDraftState();$clear($s);
        $blocked=!$review->validate($s)['valid']||!$calculation->validate($s)['valid'];
        truth($blocked,$name.' is not guarded');
    }
    foreach(Customs\Domain\ReviewValidator::CALCULATION_GRAPHS as $graph)truth((new Customs\Domain\GraphRegistry())->graph($graph)!==null,'Unknown graph '.$graph);
});
