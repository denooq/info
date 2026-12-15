<?php
declare(strict_types=1);

use Customs\Config;

function authConfig(array $auth): Config
{
    return new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-auth-config-' . bin2hex(random_bytes(6)), 'auth' => $auth]);
}

test('auth settings have safe defaults: no administrator, EDS off, 5 failures in 15 minutes', function (): void {
    $auth = authConfig([])->auth();
    same(null, $auth['admin']);
    same(false, $auth['eds']['enabled']);
    same('production', $auth['eds']['environment']);
    same(['max_failures' => 5, 'window' => 900, 'lock' => 900], $auth['throttle']);
    truth(str_ends_with(str_replace('\\', '/', $auth['allowed_users_file']), '/config/allowed_users.txt'));
});

test('auth settings merge partial groups and keep the other defaults', function (): void {
    $auth = authConfig(['eds' => ['enabled' => true, 'environment' => 'test'], 'throttle' => ['lock' => 60]])->auth();
    same(true, $auth['eds']['enabled']);
    same('test', $auth['eds']['environment']);
    same(15, $auth['eds']['timeout']);
    same(['max_failures' => 5, 'window' => 900, 'lock' => 60], $auth['throttle']);
});

test('invalid auth settings are rejected with CONFIG_INVALID', function (): void {
    foreach ([
        ['admin' => ['login' => 'admin']],
        ['admin' => ['login' => '', 'password_hash' => password_hash('x', PASSWORD_DEFAULT)]],
        ['admin' => ['login' => 'admin', 'password_hash' => 'plain-text']],
        ['eds' => ['enabled' => 'yes']],
        ['eds' => ['environment' => 'staging']],
        ['eds' => ['library' => '../evil.so']],
        ['eds' => ['timeout' => 0]],
        ['throttle' => ['max_failures' => '5']],
        ['eds' => 'on'],
    ] as $auth) {
        errorCode('CONFIG_INVALID', fn() => authConfig($auth));
    }
    errorCode('CONFIG_INVALID', fn() => new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-auth-config-x', 'auth' => 'on']));
});

test('example configuration loads and its administrator is configured', function (): void {
    $example = require dirname(__DIR__, 2) . '/config/local.example.php';
    $example['runtime_dir'] = sys_get_temp_dir() . '/customs-auth-config-' . bin2hex(random_bytes(6));
    $auth = (new Config($example))->auth();
    same('admin', $auth['admin']['login']);
    truth(password_verify('admin', $auth['admin']['password_hash']));
});
