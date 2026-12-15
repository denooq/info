<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/src/bootstrap.php';require __DIR__.'/fixtures.php';
$config=Customs\Config::load();$login=fixtureLogin($config);$store=new Customs\Storage\SessionStore($config);$created=$store->create($login['state']['id'],$login['state']['expiresAt']);
$state=$store->mutate($created['state']['id'],0,function($s){
    $s=array_replace($s,completeDraftState());
    $address='goods/goods-1/grossMass';$s['draft']['goods'][0]['grossMass']=null;
    foreach(['26792'=>'Экспортная декларация','27860'=>'CMR'] as $value=>$name){
        $id='candidate-'.$value;$ev='evidence-'.$value;
        $s['evidence'][$ev]=['documentId'=>str_repeat('a',32),'documentName'=>$name,'page'=>1,'quote'=>$value.' кг'];
        $s['candidates'][$id]=['id'=>$id,'address'=>$address,'fieldId'=>'goods.grossMass','entityId'=>'goods-1','value'=>(string)$value,'unit'=>'kg','valid'=>true,'issues'=>[],'evidenceIds'=>[$ev]];
    }
    $s['draft']['fieldStates'][$address]=['status'=>'unknown','candidateId'=>null,'evidenceIds'=>[],'conflict'=>true,'needsReview'=>true];
    if(($GLOBALS['argv'][1]??'')==='rejected'){
        // Graph 15: the AI proposed a country its quote does not contain; the field stays empty.
        $s['draft']['declaration']['dispatchCountry']=null;
        $s['evidence']['evidence-dispatch']=['documentId'=>str_repeat('a',32),'documentName'=>'Инвойс','page'=>1,'quote'=>'Country of dispatch: China'];
        $s['candidates']['candidate-dispatch']=['id'=>'candidate-dispatch','address'=>'declaration/_/dispatchCountry','fieldId'=>'declaration.dispatchCountry','entityId'=>null,'value'=>'CN','unit'=>null,'valid'=>false,'issues'=>['Значение отсутствует в приведённой цитате.'],'evidenceIds'=>['evidence-dispatch']];
        $s['draft']['fieldStates']['declaration/_/dispatchCountry']=['status'=>'unknown','candidateId'=>null,'evidenceIds'=>[],'conflict'=>false,'needsReview'=>false];
    }
    return $s;
});
echo json_encode(['token'=>$created['token'],'authToken'=>$login['token'],'state'=>$store->publicView($state)],JSON_UNESCAPED_UNICODE);
