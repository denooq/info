<?php
declare(strict_types=1);

use Customs\Auth\AuthSessionStore;
use Customs\Config;
use Customs\Http\Application;
use Customs\Http\AuthController;
use Customs\Storage\SessionStore;

function gateConfig(array $auth = []): Config
{
    return new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-gate-' . bin2hex(random_bytes(6)), 'auth' => $auth]);
}

test('work API without a login answers 401 AUTH_REQUIRED and creates no document session', function (): void {
    $config = gateConfig(); $store = new SessionStore($config); $app = new Application($config, $store);
    withRequest([], [], function () use ($app, $config): void {
        errorCode('AUTH_REQUIRED', fn() => $app->handle('POST', '/api/session'));
        errorCode('AUTH_REQUIRED', fn() => $app->handle('GET', '/api/session'));
        errorCode('AUTH_REQUIRED', fn() => $app->handle('GET', '/api/registry'));
        same([], glob($config->get('runtime_dir') . '/sessions/*') ?: []);
    });
});

test('an anonymous login-form session does not open the work API', function (): void {
    $config = gateConfig(); $app = new Application($config);
    $anonymous = (new AuthSessionStore($config))->createAnonymous();
    withRequest(['customs_auth' => $anonymous['token']], [], fn() => errorCode('AUTH_REQUIRED', fn() => $app->handle('GET', '/api/registry')));
});

test('/api/auth/me answers without a login and creates a login-form session', function (): void {
    $config = gateConfig(); $app = new Application($config);
    withRequest([], [], function () use ($app, $config): void {
        $me = $app->handle('GET', '/api/auth/me');
        same(false, $me['authenticated']);
        truth(strlen($me['csrfToken']) === 48);
        truth(is_string($_COOKIE['customs_auth'] ?? null), 'login-form cookie must be issued');
        same(false, (new AuthSessionStore($config))->find($_COOKIE['customs_auth'])['authenticated']);
    });
});

test('ended login answers 401 AUTH_EXPIRED and /api/auth/me reports it', function (): void {
    $now = kzTime('2026-12-14 10:00:00');
    $config = gateConfig();
    $store = new SessionStore($config, function () use (&$now): int { return $now; });
    $app = new Application($config, $store);
    $login = loginFixture($config, function () use (&$now): int { return $now; });
    $token = $_COOKIE['customs_auth'];
    withRequest(['customs_auth' => $token], [], function () use ($app, &$now): void {
        $app->handle('GET', '/api/registry');
        $now = kzTime('2026-12-15 00:00:00');
        errorCode('AUTH_EXPIRED', fn() => $app->handle('GET', '/api/registry'));
        same(true, $app->handle('GET', '/api/auth/me')['expired']);
    });
});

test('creating a document session needs the login CSRF token and is owned by the login', function (): void {
    $config = gateConfig(); $store = new SessionStore($config); $app = new Application($config, $store);
    $login = loginFixture($config);
    withRequest(['customs_auth' => $_COOKIE['customs_auth']], [], fn() => errorCode('CSRF_INVALID', fn() => $app->handle('POST', '/api/session')));
    $view = withRequest(['customs_auth' => $_COOKIE['customs_auth']], ['HTTP_X_CSRF_TOKEN' => $login['csrfToken']], fn() => $app->handle('POST', '/api/session'));
    same(0, $view['dataRevision']);
    $sessions = glob($config->get('runtime_dir') . '/sessions/*', GLOB_ONLYDIR);
    same(1, count($sessions));
    same($login['id'], $store->read(basename($sessions[0]))['ownerId']);
});

test('administrator login through the API replaces the cookie and opens the work API', function (): void {
    $config = gateConfig(['admin' => ['login' => 'boss', 'password_hash' => password_hash('s3cret', PASSWORD_DEFAULT)]]);
    $store = new SessionStore($config);
    withRequest([], ['REMOTE_ADDR' => '10.0.0.5'], function () use ($config, $store): void {
        $form = (new Application($config, $store))->handle('GET', '/api/auth/me');
        $formToken = $_COOKIE['customs_auth'];
        $controller = fn(string $body) => new AuthController($config, $store, null, fn(): string => $body);
        errorCode('CSRF_INVALID', fn() => $controller('{"login":"boss","password":"s3cret"}')->handle('POST', '/api/auth/login'));
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $form['csrfToken'];
        errorCode('AUTH_INVALID', fn() => $controller('{"login":"boss","password":"wrong"}')->handle('POST', '/api/auth/login'));
        $me = $controller('{"login":"boss","password":"s3cret"}')->handle('POST', '/api/auth/login');
        same([true, 'password', 'admin', 'boss'], [$me['authenticated'], $me['method'], $me['role'], $me['login']]);
        truth($_COOKIE['customs_auth'] !== $formToken, 'login must issue a new cookie');
        truth(is_array((new Application($config, $store))->handle('GET', '/api/registry')));
    });
});

test('logout needs CSRF, removes the login and its document sessions', function (): void {
    $config = gateConfig(); $store = new SessionStore($config); $app = new Application($config, $store);
    $login = loginFixture($config); $token = $_COOKIE['customs_auth'];
    $owned = ownedSession($store, $login); $other = $store->create('f' . str_repeat('0', 63), null);
    withRequest(['customs_auth' => $token], [], fn() => errorCode('CSRF_INVALID', fn() => $app->handle('POST', '/api/auth/logout')));
    same(['authenticated' => false], withRequest(['customs_auth' => $token], ['HTTP_X_CSRF_TOKEN' => $login['csrfToken']], fn() => $app->handle('POST', '/api/auth/logout')));
    truth(!is_dir($store->directory($owned['state']['id'])), 'owned document session must be deleted');
    truth(is_dir($store->directory($other['state']['id'])), 'sessions of other logins stay');
    withRequest(['customs_auth' => $token], [], fn() => errorCode('AUTH_REQUIRED', fn() => $app->handle('GET', '/api/registry')));
});

test('unknown auth route is 404', function (): void {
    $app = new Application(gateConfig());
    withRequest([], [], fn() => errorCode('NOT_FOUND', fn() => $app->handle('GET', '/api/auth/unknown')));
});
