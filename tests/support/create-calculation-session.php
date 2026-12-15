<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/src/bootstrap.php';require __DIR__.'/fixtures.php';
// Session opened on the calculation step; "--without-rates" drops all quotes to exercise the manual fallback.
$withoutRates=in_array('--without-rates',$argv,true);
$config=Customs\Config::load();$login=fixtureLogin($config);$store=new Customs\Storage\SessionStore($config);$created=$store->create($login['state']['id'],$login['state']['expiresAt']);
$state=$store->mutate($created['state']['id'],0,function($s)use($withoutRates){
    $s=array_replace($s,completeDraftState());$s['phase']='calculation';
    foreach($s['draft']['parties'] as &$party)if(in_array($party['role'],['seller','buyer'],true))foreach(['name','country','city','street','taxId','sameAsRole'] as $key)$party[$key]=null;
    unset($party);
    if($withoutRates){foreach($s['draft']['rates'] as $rate)unset($s['draft']['fieldStates']['rate/'.$rate['id'].'/value']);$s['draft']['rates']=[];}
    return $s;
},false);
echo json_encode(['token'=>$created['token'],'authToken'=>$login['token'],'state'=>$store->publicView($state)],JSON_UNESCAPED_UNICODE);
