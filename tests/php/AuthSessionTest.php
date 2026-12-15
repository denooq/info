<?php
declare(strict_types=1);

use Customs\Auth\AuthSessionStore;
use Customs\Config;

function authStoreFixture(?Closure $clock = null): AuthSessionStore
{
    return new AuthSessionStore(new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-auth-' . bin2hex(random_bytes(6))]), $clock);
}

test('login session lasts until 23:59:59 of the login day in Kazakhstan', function (): void {
    $now = kzTime('2026-12-14 10:00:00');
    $store = authStoreFixture(function () use (&$now): int { return $now; });
    $anonymous = $store->createAnonymous();
    $login = $store->login($anonymous['token'], ['method' => 'password', 'role' => 'admin', 'login' => 'admin']);
    same(kzTime('2026-12-15 00:00:00'), $login['state']['expiresAt']);
    $now = kzTime('2026-12-14 23:59:59');
    same('admin', $store->find($login['token'])['login']);
    $now = kzTime('2026-12-15 00:00:00');
    same(null, $store->find($login['token']));
    truth($store->expiredLogin($login['token']), 'ended login must be reported as expired');
});

test('activity does not extend the login session', function (): void {
    $now = kzTime('2026-12-14 23:00:00');
    $store = authStoreFixture(function () use (&$now): int { return $now; });
    $login = $store->login(null, ['method' => 'password', 'role' => 'admin', 'login' => 'admin']);
    $now = kzTime('2026-12-14 23:30:00');
    $touched = $store->touch($store->find($login['token']));
    same($now, $touched['lastActivityAt']);
    same(kzTime('2026-12-15 00:00:00'), $store->find($login['token'])['expiresAt']);
});

test('login issues a new token and the previous one is no longer accepted', function (): void {
    $store = authStoreFixture();
    $anonymous = $store->createAnonymous();
    same(false, $store->find($anonymous['token'])['authenticated']);
    $login = $store->login($anonymous['token'], ['method' => 'eds', 'role' => 'user', 'iin' => '123456789012', 'bin' => '123456789021']);
    truth($login['token'] !== $anonymous['token']);
    truth($login['state']['csrfToken'] !== $anonymous['state']['csrfToken']);
    same(null, $store->find($anonymous['token']));
    truth(!$store->expiredLogin($anonymous['token']));
    same('123456789012', $store->find($login['token'])['iin']);
});

test('malformed or guessed tokens are ignored', function (): void {
    $store = authStoreFixture();
    $login = $store->login(null, ['method' => 'password', 'role' => 'admin', 'login' => 'admin']);
    same(null, $store->find(null));
    same(null, $store->find('../../etc/passwd'));
    same(null, $store->find($login['state']['id']));
});

test('public view exposes only identity fields and the CSRF token', function (): void {
    $store = authStoreFixture();
    $login = $store->login(null, ['method' => 'eds', 'role' => 'user', 'iin' => '123456789012', 'bin' => '123456789021', 'fullName' => 'ТЕСТОВ ТЕСТ', 'organization' => 'АО "ТЕСТ"']);
    $view = AuthSessionStore::publicView($login['state']);
    same(['authenticated', 'csrfToken', 'expiresAt', 'method', 'role', 'iin', 'bin', 'fullName', 'organization'], array_keys($view));
    same(['authenticated', 'csrfToken', 'expiresAt'], array_keys(AuthSessionStore::publicView($store->createAnonymous()['state'])));
});

test('cleanup removes ended sessions and reports logged-in ones', function (): void {
    $now = kzTime('2026-12-14 12:00:00');
    $store = authStoreFixture(function () use (&$now): int { return $now; });
    $login = $store->login(null, ['method' => 'password', 'role' => 'admin', 'login' => 'admin']);
    same([], $store->cleanupExpired()['removed']);
    $now = kzTime('2026-12-15 00:00:01');
    same([$login['state']['id']], $store->cleanupExpired()['removed']);
    same([], $store->activeIds());
});
