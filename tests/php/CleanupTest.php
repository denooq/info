<?php
declare(strict_types=1);

test('expired session is deleted without browser activity and late response cannot resurrect it', function (): void {
    $now=1000; $store=sessionFixture(function()use(&$now):int{return $now;});
    $expired=$store->create(); $dir=$store->directory($expired['state']['id']);
    file_put_contents($dir.'/documents/dummy.pdf','test-document');
    file_put_contents($dir.'/ocr/dummy.json','test-ocr');
    file_put_contents($dir.'/artifacts/dummy.xml','test-artifact');
    $now=8190; $active=$store->create();
    $now=8200;
    $result=$store->cleanupExpired();
    same(1,$result['removed']); same(0,$result['errors']);
    truth(!is_dir($dir));
    truth(is_dir($store->directory($active['state']['id'])));
    errorCode('SESSION_EXPIRED',fn()=>$store->mutate($expired['state']['id'],null,fn(array $s):array=>$s,false));
    truth(!is_dir($dir));
    same(0,$store->cleanupExpired()['removed']);
});

test('cleanup only targets validated session directories inside private runtime', function (): void {
    $now=1000; $store=sessionFixture(function()use(&$now):int{return $now;});
    $session=$store->create();
    $parent=dirname($store->directory($session['state']['id']));
    mkdir($parent.'/keep-folder'); file_put_contents($parent.'/keep-folder/sentinel','keep');
    errorCode('SESSION_REQUIRED',fn()=>$store->directory('../keep-folder'));
    $now=10000; same(0,$store->cleanupExpired()['errors']);
    same('keep',file_get_contents($parent.'/keep-folder/sentinel'));
});

test('after midnight cleanup removes the login, its document sessions, challenges and old throttle entries', function (): void {
    $now = kzTime('2026-12-14 23:00:00');
    $clock = function () use (&$now): int { return $now; };
    $config = new Customs\Config(['runtime_dir' => sys_get_temp_dir() . '/customs-cleanup-' . bin2hex(random_bytes(6))]);
    $store = new Customs\Storage\SessionStore($config, $clock);
    $login = (new Customs\Auth\AuthSessionStore($config, $clock))->login(null, ['method' => 'password', 'role' => 'admin', 'login' => 'admin'])['state'];
    $owned = ownedSession($store, $login);
    $orphan = $store->create(str_repeat('f', 64), kzTime('2026-12-15 00:00:00'));
    (new Customs\Auth\ChallengeStore($config, $clock))->issue($login['id'], 'example.kz');
    (new Customs\Auth\LoginThrottle($config, $clock))->recordFailure(['ip:10.0.0.9']);
    $before = Customs\Auth\Cleanup::run($config, $store, $clock);
    same([1, 0, 0, 0], [$before['removed'], $before['logins'], $before['challenges'], $before['throttle']]);
    truth(is_dir($store->directory($owned['state']['id'])));
    truth(!is_dir($store->directory($orphan['state']['id'])));
    $now = kzTime('2026-12-15 00:00:01');
    $after = Customs\Auth\Cleanup::run($config, $store, $clock);
    truth(!is_dir($store->directory($owned['state']['id'])));
    same([1, 1, 1, 1, 0], [$after['removed'], $after['logins'], $after['challenges'], $after['throttle'], $after['errors']]);
    same([], (new Customs\Auth\AuthSessionStore($config, $clock))->activeIds());
});
