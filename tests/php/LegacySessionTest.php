<?php
declare(strict_types=1);
test('an upload with a chosen kind becomes one user document; an unknown or unavailable code is rejected',function():void {
    $config=new Customs\Config(['runtime_dir'=>sys_get_temp_dir().'/customs-kinds-'.bin2hex(random_bytes(6)),'max_files'=>2]);$store=new Customs\Storage\SessionStore($config);$s=$store->create()['state'];
    $uploads=new Customs\Documents\Uploads($config,$store);$file=dirname(__DIR__,2).'/reference/source-documents/example2/авиа.pdf';
    $s=$uploads->addFromPath($s['id'],$file,'авиа.pdf',$s['dataRevision'],false,'02017');
    $first=array_key_first($s['documents']);same('02017',$s['documents'][$first]['documentKind']);same('uploading',$s['phase']);
    same([[$first,'02017','user']],array_map(fn($b)=>[$b['fileId'],$b['code'],$b['origin']],Customs\Documents\Intake::activeBlocks($s)));
    errorCode('DOCUMENT_KIND_UNKNOWN',fn()=>$uploads->addFromPath($s['id'],$file,'x.pdf',$s['dataRevision'],false,'CMR'));
    errorCode('DOCUMENT_KIND_UNAVAILABLE',fn()=>$uploads->addFromPath($s['id'],$file,'x.pdf',$s['dataRevision'],false,'07013'));
    $s=$uploads->addFromPath($s['id'],$file,'комплект.pdf',$s['dataRevision']);same([array_key_last($s['documents'])],Customs\Documents\Intake::unclassifiedFiles($s));
    errorCode('FILE_COUNT_LIMIT',fn()=>$uploads->addFromPath($s['id'],$file,'third.pdf',$s['dataRevision'],false,'02017'));
    $s=$store->mutate($s['id'],null,function($s){$s['phase']='reviewing';$s['intake']['pending']=false;return $s;},false);
    $s=$uploads->remove($s['id'],$first,$s['dataRevision']);same('documents',$s['phase']);same(true,$s['intake']['pending']);
    truth(!array_key_exists('uploadGroups',$store->publicView($s)),'upload groups are no longer exposed');
});
test('legacy session migration preserves TTL, manual evidence and files but removes export navigation',function():void {
    $store=sessionFixture();$s=$store->create()['state'];$fileId=str_repeat('a',32);unset($s['schemaVersion'],$s['profile'],$s['uploadGroups']);$s['registryVersion']='0.1.0';$s['phase']='ready';$s['draft']['goods'][0]['description']='Ручное значение';$s['draft']['fieldStates']['goods/goods-1/description']=['status'=>'manual','evidenceIds'=>['e1']];$s['evidence']['e1']=['documentId'=>$fileId,'quote'=>'Ручное значение'];$s['documents'][$fileId]=['id'=>$fileId,'hash'=>'abc','status'=>'recognized'];$s['artifactSet']=['revision'=>0];$s['jobs']['old']=['kind'=>'generate','status'=>'queued'];
    $m=Customs\Storage\SessionMigration::upgrade($s);same($s['id'],$m['id']);same($s['expiresAt'],$m['expiresAt']);same($s['evidence'],$m['evidence']);same($s['draft'],$m['draft']);same('recognized',$m['documents'][$fileId]['status']);same('reviewing',$m['phase']);same(null,$m['artifactSet']);same('cancelled',$m['jobs']['old']['status']);
    same([$fileId],Customs\Documents\Intake::unclassifiedFiles($m));same([],Customs\Documents\Intake::activeBlocks($m));
    $m['schemaVersion']=99;errorCode('SESSION_VERSION',fn()=>Customs\Storage\SessionMigration::upgrade($m));
});
test('session reader migrates a persisted legacy JSON and rejects unknown schema without changing TTL',function():void {
    $store=sessionFixture();$s=$store->create()['state'];$path=$store->directory($s['id']).'/state.json';unset($s['schemaVersion']);$s['phase']='generating';
    file_put_contents($path,json_encode($s,JSON_THROW_ON_ERROR));$read=$store->read($s['id']);same(2,$read['schemaVersion']);same('reviewing',$read['phase']);same($s['expiresAt'],$read['expiresAt']);
    $store->mutate($s['id'],0,fn($s)=>$s,false);same(2,json_decode(file_get_contents($path),true)['schemaVersion']);
    $read['schemaVersion']=42;file_put_contents($path,json_encode($read,JSON_THROW_ON_ERROR));errorCode('SESSION_VERSION',fn()=>$store->read($s['id']));
});
