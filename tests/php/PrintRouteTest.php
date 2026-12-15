<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Config;
use Customs\Storage\SessionStore;

function printRouteCall(Customs\Http\Application $app, string $token, string $method, string $path): mixed
{
    $previous=$_COOKIE['customs_session']??null;$_COOKIE['customs_session']=$token;
    try { return $app->handle($method,$path); }
    finally { if($previous===null)unset($_COOKIE['customs_session']);else $_COOKIE['customs_session']=$previous; }
}

test('GET /api/print/declaration needs the current calculation and returns an inline PDF; export stays disabled', function(): void {
    $config=new Config(['runtime_dir'=>sys_get_temp_dir().'/customs-test-'.bin2hex(random_bytes(8))]);
    $store=new SessionStore($config);$session=ownedSession($store,loginFixture($config));$id=$session['state']['id'];$token=$session['token'];
    $app=new Customs\Http\Application($config,$store);$fixture=completeDraftState();
    $store->mutate($id,null,function(array $s)use($fixture):array{$s['draft']=$fixture['draft'];$s['phase']='calculation';return $s;},false);
    errorCode('CALC_STALE',fn()=>printRouteCall($app,$token,'GET','/api/print/declaration'));
    $store->mutate($id,null,function(array $s):array{$s['calculation']=(new Customs\Domain\Calculator())->calculate($s);$s['phase']='calculated';return $s;},false);
    $response=printRouteCall($app,$token,'GET','/api/print/declaration');
    truth($response instanceof Customs\Http\PdfResponse);truth(str_starts_with($response->bytes,'%PDF'));
    same([],glob($store->directory($id).'/scratch/print-*')?:[]);
    $store->mutate($id,null,function(array $s):array{$s['calculation']['dataRevision']--;return $s;},false);
    errorCode('CALC_STALE',fn()=>printRouteCall($app,$token,'GET','/api/print/declaration'));
    $_SERVER['HTTP_X_CSRF_TOKEN']=$store->read($id)['csrfToken'];
    try { errorCode('EXPORT_DISABLED',fn()=>printRouteCall($app,$token,'POST','/api/confirm')); }
    finally { unset($_SERVER['HTTP_X_CSRF_TOKEN']); }
});
