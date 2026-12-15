<?php
declare(strict_types=1);

use Customs\Config;
use Customs\Http\Application;
use Customs\Storage\SessionStore;

test('a document session of another login looks absent', function (): void {
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-owner-' . bin2hex(random_bytes(6))]);
    $store = new SessionStore($config);
    $first = loginFixture($config); $firstToken = $_COOKIE['customs_auth'];
    $session = ownedSession($store, $first);
    $second = loginFixture($config); $secondToken = $_COOKIE['customs_auth'];
    $app = new Application($config, $store);
    [$previous] = [$_COOKIE];
    try {
        $_COOKIE = ['customs_auth' => $firstToken, 'customs_session' => $session['token']];
        same(0, $app->handle('GET', '/api/session/mapping.json') === null ? -1 : 0);
        $_COOKIE = ['customs_auth' => $secondToken, 'customs_session' => $session['token']];
        errorCode('SESSION_REQUIRED', fn() => $app->handle('GET', '/api/session/mapping.json'));
        $unowned = $store->create();
        $_COOKIE = ['customs_auth' => $firstToken, 'customs_session' => $unowned['token']];
        errorCode('SESSION_REQUIRED', fn() => $app->handle('GET', '/api/session/mapping.json'));
    } finally { $_COOKIE = $previous; }
    truth($second['id'] !== $first['id']);
});

test('document session created at 23:00 ends with its login at 23:59:59', function (): void {
    $now = kzTime('2026-12-14 23:00:00'); $clock = function () use (&$now): int { return $now; };
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-owner-' . bin2hex(random_bytes(6)), 'session_ttl' => 7200]);
    $store = new SessionStore($config, $clock);
    $login = loginFixture($config, $clock);
    $session = ownedSession($store, $login);
    same(kzTime('2026-12-15 00:00:00'), $session['state']['expiresAt']);
    $now = kzTime('2026-12-14 23:30:00');
    $renewed = $store->mutate($session['state']['id'], null, fn(array $s): array => $s, false, true);
    same(kzTime('2026-12-15 00:00:00'), $renewed['expiresAt']);
    same($login['id'], $renewed['ownerId']);
});

test('morning document session keeps the 2-hour idle limit inside the login day', function (): void {
    $now = kzTime('2026-12-14 09:00:00'); $clock = function () use (&$now): int { return $now; };
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-owner-' . bin2hex(random_bytes(6)), 'session_ttl' => 7200]);
    $store = new SessionStore($config, $clock);
    $session = ownedSession($store, loginFixture($config, $clock));
    same(kzTime('2026-12-14 11:00:00'), $session['state']['expiresAt']);
});

test('cleanup removes document sessions whose login has ended', function (): void {
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-owner-' . bin2hex(random_bytes(6))]);
    $store = new SessionStore($config);
    $live = loginFixture($config); $liveSession = ownedSession($store, $live);
    $goneSession = $store->create(str_repeat('e', 64), null);
    $legacy = $store->create();
    same(1, $store->cleanupExpired([$live['id']])['removed']);
    truth(is_dir($store->directory($liveSession['state']['id'])));
    truth(!is_dir($store->directory($goneSession['state']['id'])));
    truth(is_dir($store->directory($legacy['state']['id'])), 'unowned sessions keep their own TTL');
});
