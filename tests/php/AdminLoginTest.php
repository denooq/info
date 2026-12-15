<?php
declare(strict_types=1);

use Customs\Auth\AuthService;
use Customs\Auth\AuthSessionStore;
use Customs\Auth\LoginThrottle;
use Customs\Config;

/** @return array{AuthService, AuthSessionStore} */
function adminFixture(?array $admin): array
{
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-admin-' . bin2hex(random_bytes(6)), 'auth' => ['admin' => $admin]]);
    $sessions = new AuthSessionStore($config);
    return [new AuthService($config, $sessions, new LoginThrottle($config)), $sessions];
}

test('administrator with the right credentials gets an admin session', function (): void {
    [$service, $sessions] = adminFixture(['login' => 'boss', 'password_hash' => password_hash('s3cret', PASSWORD_DEFAULT)]);
    $anonymous = $sessions->createAnonymous();
    $login = $service->loginAdmin('boss', 's3cret', $anonymous['token'], '10.0.0.5');
    same(['password', 'admin', 'boss', true], [$login['state']['method'], $login['state']['role'], $login['state']['login'], $login['state']['authenticated']]);
    same(null, $sessions->find($anonymous['token']));
});

test('wrong login and wrong password give the same message', function (): void {
    [$service] = adminFixture(['login' => 'boss', 'password_hash' => password_hash('s3cret', PASSWORD_DEFAULT)]);
    foreach ([['boss', 'nope'], ['other', 's3cret'], ['', '']] as [$login, $password]) {
        try { $service->loginAdmin($login, $password, null, '10.0.0.5'); throw new RuntimeException('login must fail'); }
        catch (Customs\Http\ApiError $error) { same(['AUTH_INVALID', 'Неверный логин или пароль', 401], [$error->errorCode, $error->getMessage(), $error->status]); }
    }
});

test('without a configured administrator every attempt fails the same way', function (): void {
    [$service] = adminFixture(null);
    errorCode('AUTH_INVALID', fn() => $service->loginAdmin('admin', 'admin', null, '127.0.0.1'));
});

test('example credentials work from this computer only', function (): void {
    [$service] = adminFixture(['login' => 'admin', 'password_hash' => AuthService::EXAMPLE_ADMIN_HASH]);
    errorCode('AUTH_INVALID', fn() => $service->loginAdmin('admin', 'admin', null, '203.0.113.7'));
    same('admin', $service->loginAdmin('admin', 'admin', null, '127.0.0.1')['state']['login']);
    same('admin', $service->loginAdmin('admin', 'admin', null, '::1')['state']['login']);
});

test('failed administrator logins are throttled even with the right password later', function (): void {
    [$service] = adminFixture(['login' => 'boss', 'password_hash' => password_hash('s3cret', PASSWORD_DEFAULT)]);
    for ($i = 0; $i < 5; $i++) errorCode('AUTH_INVALID', fn() => $service->loginAdmin('boss', 'bad', null, '10.0.0.9'));
    errorCode('AUTH_THROTTLED', fn() => $service->loginAdmin('boss', 's3cret', null, '10.0.0.9'));
    errorCode('AUTH_THROTTLED', fn() => $service->loginAdmin('Boss', 's3cret', null, '10.0.0.10'));
});
