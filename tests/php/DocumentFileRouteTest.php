<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Config;
use Customs\Storage\SessionStore;

function documentFileCall(Customs\Http\Application $app, string $token, string $path): mixed
{
    $previous=$_COOKIE['customs_session']??null;$_COOKIE['customs_session']=$token;
    try { return $app->handle('GET',$path); }
    finally { if($previous===null)unset($_COOKIE['customs_session']);else $_COOKIE['customs_session']=$previous; }
}

test('GET /api/documents/{id}/file opens a stored source document of the session only', function(): void {
    $config=new Config(['runtime_dir'=>sys_get_temp_dir().'/customs-test-'.bin2hex(random_bytes(8))]);
    $store=new SessionStore($config);$session=ownedSession($store,loginFixture($config));$id=$session['state']['id'];$token=$session['token'];
    $app=new Customs\Http\Application($config,$store);$documentId=str_repeat('a',32);
    $path=$store->documentPath($id,$documentId,'pdf');@mkdir(dirname($path),0777,true);file_put_contents($path,"%PDF-1.4\n");
    $store->mutate($id,null,function(array $s)use($documentId):array{$s['documents'][$documentId]=['id'=>$documentId,'name'=>'Инвойс 1.pdf','mime'=>'application/pdf','size'=>9,'pages'=>1,'hash'=>'x','storageName'=>$documentId.'.pdf','extension'=>'pdf','status'=>'done','error'=>null];return $s;},false);
    $response=documentFileCall($app,$token,'/api/documents/'.$documentId.'/file');
    truth($response instanceof Customs\Http\FileResponse);same($path,$response->path);same('application/pdf',$response->mime);same('Инвойс 1.pdf',$response->name);
    errorCode('DOCUMENT_NOT_FOUND',fn()=>documentFileCall($app,$token,'/api/documents/'.str_repeat('b',32).'/file'));
    unlink($path);
    errorCode('DOCUMENT_GONE',fn()=>documentFileCall($app,$token,'/api/documents/'.$documentId.'/file'));
});
