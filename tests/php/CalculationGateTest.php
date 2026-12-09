<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

test('the review gate sees an unconfirmed tariff through calculation validation', function(): void {
    $config=new Customs\Config(['runtime_dir'=>sys_get_temp_dir().'/customs-test-'.bin2hex(random_bytes(8))]);
    $store=new Customs\Storage\SessionStore($config);$session=$store->create();$fixture=completeDraftState();
    $state=$store->mutate($session['state']['id'],null,function(array $s)use($fixture):array{$s['draft']=$fixture['draft'];$s['draft']['goods'][0]['tariffConfirmed']=false;return $s;},false);
    $view=$store->publicView($state);
    truth($view['reviewValidation']['valid']);truth(!$view['calculationValidation']['valid']);
    truth(in_array('goods/goods-1/tariffConfirmed',array_column($view['calculationValidation']['errors'],'address'),true));
});
