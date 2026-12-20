<?php
declare(strict_types=1);

function completeDraftState(int $goodsCount=1): array
{
    $r=new Customs\Domain\Registry(); $draft=(new Customs\Domain\Draft($r))->empty();
    $draft['goods']=[];
    for($i=0;$i<$goodsCount;$i++)$draft['goods'][]=['id'=>'goods-'.($i+1),...(new Customs\Domain\Draft($r))->row('goods')];
    $draft['documents']=[['id'=>'doc-invoice',...(new Customs\Domain\Draft($r))->row('document')],['id'=>'doc-contract',...(new Customs\Domain\Draft($r))->row('document')]];
    $draft['rates']=[['id'=>'rate-usd',...(new Customs\Domain\Draft($r))->row('rate')]];
    foreach($r->fields() as $f){
        if(in_array('calculated',$f['acquisition'],true))continue;
        $collection=$r->data()['scopes'][$f['scope']]['collection'];
        $indices=$collection===null?[null]:array_keys($draft[$collection]);
        foreach($indices as $i){
            $row=&$draft[$collection??$f['scope']];if($i!==null)$row=&$draft[$collection][$i];
            // The container load follows the containers of the goods item until the user sets it.
            if(in_array($f['key'],['role','stage','containerLoads','listSheets'],true)||isset($f['fixedValue']))continue;
            $row[$f['key']]=match($f['type']) {
                'boolean'=>false, 'decimal'=>'0', 'integer'=>1, 'date'=>'2026-10-28',
                'enum'=>$f['values'][0]??'test', 'code'=>'00', 'identifier'=>'040340007232',
                'string-list','date-list','code-list'=>[],default=>'Проверочные данные',
            };
            if($f['key']==='sameAsRole')$row[$f['key']]=null;
            $id=$i===null?null:$row['id'];
            $draft['fieldStates'][Customs\Domain\Draft::address($f['scope'],$id,$f['key'])]=['status'=>'manual','candidateId'=>null,'evidenceIds'=>[]];
            unset($row);
        }
    }
    $draft['declaration']=array_replace($draft['declaration'],[
        'dispatchCountry'=>'CN','destinationCountry'=>'KZ','originCountry'=>'CN','packageCount'=>34,'tradeCountry'=>'CN','deliveryCode'=>'CPT','deliveryPlace'=>'ALMATY','invoiceCurrency'=>'USD','transactionCode'=>'010','transactionFeature'=>'00','borderOfficeCode'=>'55411','borderOfficeCountry'=>'KZ','locationCode'=>'11','locationRegistration'=>'001','locationCountry'=>'KZ','locationOfficeCode'=>'55411','shipmentPackageIds'=>['package-1'],'feeBase'=>'25950','feeAdditional'=>'0',
    ]);
    // Shipment mass totals come from documents only; the fixture has none, so no reconciliation is due.
    $draft['declaration']['grossMassTotal']=$draft['declaration']['netMassTotal']=null;
    foreach($draft['parties'] as &$p){$p['country']='KZ';$p['identifierKind']='1';}unset($p);
    foreach($draft['transports'] as &$p){$p['mode']='31';$p['country']='KZ';$p['transportType']='31';}unset($p);
    foreach($draft['goods'] as $i=>&$g){
        $line='manual-line-'.($i+1);$draft['sourceLines'][$line]=['id'=>$line,'origin'=>'manual','quote'=>'Проверочная строка '.($i+1)];
        $g=array_replace($g,['description'=>'Проверочный товар '.($i+1),'commodityCode'=>'2915310000','originCountry'=>'CN','grossMass'=>'27860','netMass'=>'24480','invoiceValue'=>'37454.40','sourceLineIds'=>[$line],'packageKind'=>'PX','packageQuantity'=>$i===0?34:0,'preferenceFee'=>'ОО','preferenceDuty'=>'ОО','preferenceExcise'=>'ОО','preferenceVat'=>'ОО','previousProcedure'=>'00','movementFeature'=>'000','prohibitionCodes'=>['000'],'intellectualPropertyCode'=>'0','dutyRate'=>'5','vatRate'=>'16','groupConfirmed'=>true,'additionalInfoCode'=>null,'preferentialOrigin'=>null,'massWithoutPackage'=>null,'quotaRemainder'=>null,'quotaUnit'=>null,'quotaWriteOff'=>null,'previousDocuments'=>[]]);
        $draft['declaration']['signatoryIdentityDocument']=null;
        // Graph 31 block 2: the packaging kind follows the package rows of the item, as after recognition.
        unset($draft['fieldStates']['goods/'.$g['id'].'/packageKinds']);
    }unset($g);
    foreach($draft['documents'] as $i=>&$doc)$doc=array_replace($doc,['kind'=>$i===0?'04021':'03011','presentationCode'=>'0','dateRequired'=>true,'goodsIds'=>array_column($draft['goods'],'id')]);unset($doc);
    $draft['rates'][0]=array_replace($draft['rates'][0],['currency'=>'USD','value'=>'455.63','nominal'=>'1','date'=>'2026-10-28','source'=>'Проверочный курс, только для теста','confirmed'=>true]);
    $draft['keden']=array_replace($draft['keden'],['officeCode'=>'55411','rateType'=>'1','fillerType'=>'0','filledBy'=>'1','personId'=>'test-person']);
    // Questions of the «Опросник» tab are answered, so the graph tabs are open.
    $draft['facts']=['container'=>['value'=>'no','source'=>'default','evidenceIds'=>[]],'delay'=>['value'=>'no','source'=>'user','evidenceIds'=>[]],'paid'=>['value'=>'no','source'=>'user','evidenceIds'=>[]]];
    foreach($draft['goods'] as $g)$draft['facts']['quota:'.$g['id']]=['value'=>'no','source'=>'user','evidenceIds'=>[]];
    $draft['graphsUnlocked']=true;
    $state=['draft'=>$draft,'candidates'=>[],'evidence'=>[],'documents'=>[],'dataRevision'=>1,'registryVersion'=>'0.1.0','phase'=>'reviewing'];
    $state=(new Customs\Domain\StatutoryRules())->apply($state);
    foreach($state['draft']['goods'] as &$goods)$goods['tariffConfirmed']=true;
    unset($goods);
    return (new Customs\Domain\StatutoryRules())->apply($state);
}

/** An administrator login for browser tests; document sessions of a fixture belong to it. */
function fixtureLogin(Customs\Config $config): array
{
    return (new Customs\Auth\AuthSessionStore($config))->login(null, ['method' => 'password', 'role' => 'admin', 'login' => 'admin']);
}
