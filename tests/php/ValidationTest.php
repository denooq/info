<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

test('all required initial data is checked; zero, false and inapplicability are separate from unknown',function():void{
    $v=new Customs\Domain\Validator(new Customs\Domain\Registry());$s=completeDraftState();$valid=$v->validate($s);
    truth($valid['valid'],json_encode($valid['errors'],JSON_UNESCAPED_UNICODE));
    foreach(['paymentFactsAvailable'] as $key){$copy=$s;$copy['draft']['declaration'][$key]=null;truth(!$v->validate($copy)['valid'],$key);}
    $copy=$s;$copy['draft']['goods'][0]['statisticalAddition']=null;truth(!$v->validate($copy)['valid']);
    // Graph 31: a goods container missing from the shipment list is not accepted.
    $s['draft']['declaration']['containerNumbers']=['MSKU1234567'];$s['draft']['goods'][0]['containerNumbers']=['TGHU7654321'];truth(!$v->validate($s)['valid']);truth((bool)array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'],fn($e)=>$e['code']==='CONTAINER_UNKNOWN'));
    $s['draft']['declaration']['containerNumbers']=[];$s['draft']['goods'][0]['containerNumbers']=[];
    $s['draft']['declaration']['container']=false;same(true,$v->validate($s)['valid']);
    $s['draft']['parties'][0]['name']=null;errorCode('DECLARATION_INVALID',fn()=>$v->requireValid($s));
});
test('conflicts, party cycles, missing rates and unknown source lines block the server',function():void{
    $v=new Customs\Domain\Validator(new Customs\Domain\Registry());
    foreach(['conflict','cycle','rate','group','tariff'] as $case){
        $s=completeDraftState();
        if($case==='conflict'){$s['draft']['fieldStates']['goods/goods-1/grossMass']['conflict']=true;$s['draft']['goods'][0]['grossMass']=null;}
        if($case==='cycle')$s['draft']['parties'][0]['sameAsRole']='seller';
        if($case==='rate')$s['draft']['rates']=[];
        if($case==='group')$s['draft']['goods'][0]['sourceLineIds']=['unknown-source-line'];
        if($case==='tariff')$s['draft']['goods'][0]['tariffConfirmed']=false;
        truth(!$v->validate($s)['valid'],$case);
    }
    // A filled field with variants from other documents is not a conflict: the variants stay in the source window.
    $s=completeDraftState();$s['draft']['fieldStates']['goods/goods-1/grossMass']['conflict']=true;
    truth(!in_array('CONFLICT',array_column((new Customs\Domain\ReviewValidator())->validate($s)['errors'],'code'),true),'filled conflict');
});
test('shared invoice and pallets do not duplicate identity; grouping rejects inconsistent classification',function():void{
    $s=completeDraftState(2);$model=new Customs\Domain\Entities(new Customs\Domain\Registry());
    same(true,(new Customs\Domain\Validator(new Customs\Domain\Registry()))->validate($s)['valid']);
    $calc=(new Customs\Domain\Calculator())->calculate($s);same(34,$calc['packageCount']);same(2,$calc['goodsCount']);
    $merged=$model->change($s,['scope'=>'goods','action'=>'merge','ids'=>['goods-1','goods-2'],'mode'=>'sum','confirmed'=>true]);
    same('74908.80',$merged['draft']['goods'][0]['invoiceValue']);same(2,count($merged['draft']['goods'][0]['sourceLineIds']));
    $s['draft']['goods'][1]['commodityCode']='3506910000';errorCode('GROUP_INCOMPATIBLE',fn()=>$model->change($s,['scope'=>'goods','action'=>'merge','ids'=>['goods-1','goods-2'],'mode'=>'sum','confirmed'=>true]));
    $split=$model->change($merged,['scope'=>'goods','action'=>'split','id'=>'goods-1','sourceLineIds'=>['manual-line-2']]);
    same(2,count($split['draft']['goods']));same(null,$split['draft']['goods'][0]['invoiceValue']);
});

test('missing document types are review warnings and a cost row alone is a calculated DTS component',function():void {
    $s=completeDraftState();foreach($s['draft']['documents'] as &$document)$document['kind']='99999';unset($document);
    $s['draft']['costs'][]=['id'=>'test-cost','kind'=>'freight','direction'=>'addition','amount'=>'1','currency'=>'KZT','includedInPrice'=>false,'basis'=>'Проверочный участок','evidenceIds'=>[],'allocationBasis'=>'value','allocationConfirmed'=>true,'goodsIds'=>['goods-1']];
    $errors=(new Customs\Domain\Validator(new Customs\Domain\Registry()))->validate($s)['errors'];
    // Graph 44 does not feed the calculation: missing document kinds are review warnings.
    $documents=array_values(array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'],fn($e)=>$e['code']==='DOCUMENT_REQUIRED'));same(1,count($documents));same(['warning'],array_values(array_unique(array_column($documents,'severity'))));
    // VAL-44-03: no purchase document at all is one entry; the invoice without the contract is the contract entry.
    truth(str_contains($documents[0]['message'],'инвойса'));truth(str_contains($documents[0]['message'],'04022'));
    $invoice=$s;$invoice['draft']['documents'][0]['kind']='04021';
    $contract=array_values(array_filter((new Customs\Domain\ReviewValidator())->validate($invoice)['errors'],fn($e)=>$e['code']==='DOCUMENT_REQUIRED'));same(1,count($contract));truth(str_contains($contract[0]['message'],'контракта'));
    same([],array_values(array_filter($errors,fn($e)=>str_starts_with($e['address'],'cost/')||str_starts_with($e['address'],'declaration/'))),json_encode($errors,JSON_UNESCAPED_UNICODE));
    $calc=(new Customs\Domain\Calculator())->calculate($s);same(1,count($calc['costs']));same('freight',$calc['costs'][0]['kind']);
});
