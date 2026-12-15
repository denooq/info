<?php
declare(strict_types=1);

// Runs inside the tests/eds image: real KalkanCrypt, test keys of the SDK mounted at $argv[1].
require '/app/src/bootstrap.php';

use Customs\Auth\EdsFailure;
use Customs\Auth\KalkanEdsVerifier;
use Customs\Config;

$sdk = $argv[1] ?? '/sdk';
$lib = '/tmp/kalkan';
@mkdir($lib, 0700, true);
exec('unzip -o -j -q ' . escapeshellarg("$sdk/C/Linux/C/libs/v2.0.12/C_libs.zip") . ' "*libkalkancryptwr-64.so.2.0.12" -d ' . escapeshellarg($lib), $_, $code);
if ($code !== 0 || !is_file("$lib/libkalkancryptwr-64.so.2.0.12")) { fwrite(STDERR, "libkalkancryptwr-64.so.2.0.12 not found in C_libs.zip\n"); exit(1); }
$keys = "$sdk/Keys and Certs/Gost2015/2026.05.08-2027.05.07";
$failures = 0;

function check(string $name, bool $passed, string $detail = ''): void
{
    global $failures;
    echo ($passed ? 'OK   ' : 'FAIL '), $name, $passed || $detail === '' ? '' : " — $detail", "\n";
    if (!$passed) $failures++;
}

function keyFile(string $dir): string
{
    $found = glob("$dir/*.p12") ?: [];
    if (count($found) !== 1) throw new RuntimeException("no single key in $dir");
    return $found[0];
}

function sign(string $p12, string $data): string
{
    global $lib;
    $cms = shell_exec('php-kalkan -d ffi.enable=1 /app/tests/eds/sign.php ' . implode(' ', array_map('escapeshellarg', [$lib, $p12, 'Qwerty12', $data])));
    if (!is_string($cms) || $cms === '') throw new RuntimeException('signing failed for ' . basename($p12));
    return $cms;
}

function verifier(string $environment): KalkanEdsVerifier
{
    global $lib;
    return new KalkanEdsVerifier(new Config(['runtime_dir' => '/tmp/runtime', 'auth' => ['eds' => [
        'enabled' => true, 'environment' => $environment, 'php_binary' => '/usr/local/bin/php-kalkan', 'library_dir' => $lib, 'timeout' => 15,
    ]]]));
}

function outcome(callable $action): array|string
{
    try { return $action(); } catch (EdsFailure $failure) { return $failure->reason . ' (' . $failure->getMessage() . ')'; }
}

$test = verifier('test');
$challenge = base64_encode(random_bytes(32));
$legal = "$keys/Юридическое лицо";
// In this SDK the folders "Информационная система" and "Казначейство клиент" hold each other's keys.
$roles = ['Сотрудник организации' => 'Сотрудник организации', 'Первый руководитель' => 'Первый руководитель',
    'Сотрудник с правом подписи' => 'Сотрудник с правом подписи', 'Казначейство клиент' => 'Информационная система'];
// Signing reads the system trust store, so every signature is made first.
$signed = [];
foreach ($roles as $role => $folder) $signed[$role] = sign(keyFile("$legal/$folder/valid"), $challenge);
$signed['individual'] = sign(keyFile("$keys/Физическое лицо/valid"), $challenge);
$signed['system'] = sign(keyFile("$legal/Казначейство клиент/valid"), $challenge);
// The whole login: a challenge of the login form, signed by the employee, checked against the allowed users file.
$loginConfig = new Config(['runtime_dir' => '/tmp/runtime-login', 'auth' => ['allowed_users_file' => '/tmp/allowed_users.txt', 'eds' => ['enabled' => true, 'environment' => 'test', 'php_binary' => '/usr/local/bin/php-kalkan', 'library_dir' => $lib]]]);
$sessions = new Customs\Auth\AuthSessionStore($loginConfig);
$form = $sessions->createAnonymous()['state'];
$challenges = new Customs\Auth\ChallengeStore($loginConfig);
$loginChallenge = $challenges->issue($form['id'], 'localhost');
$loginSignature = sign(keyFile("$legal/Сотрудник организации/valid"), $loginChallenge['data']);
// Verification must not lean on it: on PS.kz the system store has no NUC roots, only resources/eds/ca counts.
exec('rm -f /etc/pki/ca-trust/source/anchors/*gost*2022* && update-ca-trust extract', $_, $code);
check('тестовые корни НУЦ убраны из системного хранилища', $code === 0);

foreach ($roles as $role => $folder) {
    $subject = outcome(fn() => $test->verify($challenge, $signed[$role]));
    check("юрлицо «{$role}»: подпись проверена, ИИН и БИН из сертификата", is_array($subject)
        && preg_match('/IIN\d{12}$/', (string) $subject['iin']) && preg_match('/BIN\d{12}$/', (string) $subject['bin'])
        && in_array('1.2.398.3.3.4.1.2', $subject['extendedKeyUsage'], true), json_encode($subject, JSON_UNESCAPED_UNICODE));
}

$other = outcome(fn() => $test->verify(base64_encode(random_bytes(32)), $signed['Сотрудник организации']));
check('подпись над другими данными отклонена', is_string($other) && str_starts_with($other, EdsFailure::SIGNATURE), is_string($other) ? $other : 'accepted');

$individual = outcome(fn() => $test->verify($challenge, $signed['individual']));
check('физлицо: в назначении ключа нет 1.2.398.3.3.4.1.2', is_array($individual) && !in_array('1.2.398.3.3.4.1.2', $individual['extendedKeyUsage'], true), json_encode($individual, JSON_UNESCAPED_UNICODE));

$system = outcome(fn() => $test->verify($challenge, $signed['system']));
check('информационная система: нет ИИН', is_array($system) && !preg_match('/\d{12}/', (string) $system['iin']), json_encode($system, JSON_UNESCAPED_UNICODE));

$production = outcome(fn() => verifier('production')->verify($challenge, $signed['Сотрудник организации']));
check('тестовый ключ при рабочих корнях НУЦ отклонён как чужой', is_string($production) && str_starts_with($production, EdsFailure::ISSUER), is_string($production) ? $production : 'accepted');

// The SDK sample (2018) carries its data inside; passed as detached data, its certificate has long expired.
$sample = file_get_contents("$sdk/C/Linux/C/test/example/test_CMS_GOST.txt");
$der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $sample));
$content = base64_encode('Testovaya podpis! Esli vi eto chitaete, znachit podpis proverena!');
$expired = outcome(fn() => $test->verify($content, base64_encode($der)));
check('истёкший сертификат образца SDK отклонён по сроку', is_string($expired) && str_starts_with($expired, EdsFailure::VALIDITY), is_string($expired) ? $expired : 'accepted');

$broken = outcome(fn() => $test->verify($challenge, base64_encode('not a CMS')));
check('мусор вместо подписи отклонён как неверная подпись', is_string($broken) && str_starts_with($broken, EdsFailure::SIGNATURE), is_string($broken) ? $broken : 'accepted');

$service = fn(): Customs\Auth\AuthService => new Customs\Auth\AuthService($loginConfig, $sessions, new Customs\Auth\LoginThrottle($loginConfig), $challenges, new Customs\Auth\FileAllowedUsers('/tmp/allowed_users.txt'));
$subject = $test->verify($challenge, $signed['Сотрудник организации']);
$pair = preg_replace('/\D/', '', $subject['bin']) . ';' . preg_replace('/\D/', '', $subject['iin']);
file_put_contents('/tmp/allowed_users.txt', $pair . "
");
try {
    $login = $service()->loginEds($loginChallenge['id'], $loginSignature, $form, null, verifier('test'), '127.0.0.1')['state'];
    check('вход по ЭЦП сотрудника: сессия с ИИН, БИН, ФИО и организацией', $login['method'] === 'eds' && $login['bin'] . ';' . $login['iin'] === $pair && $login['fullName'] !== '' && $login['organization'] !== '', json_encode($login, JSON_UNESCAPED_UNICODE));
} catch (Throwable $error) { check('вход по ЭЦП сотрудника', false, $error->getMessage()); }

$probe = outcome(fn() => ['roots' => verifier('production')->probe()]);
check('проверка платформы: библиотека загружается и принимает корни', is_array($probe) && $probe['roots'] === 2, json_encode($probe));
$platform = Customs\Platform::check(new Config(['runtime_dir' => '/tmp', 'auth' => ['eds' => ['enabled' => true, 'php_binary' => '/usr/local/bin/php-kalkan', 'library_dir' => $lib]]]));
check('bin/check-platform.php: proc_open и библиотека ЭЦП', $platform['eds']['proc_open'] === true && str_starts_with($platform['eds']['library'], 'OK'), json_encode($platform['eds'], JSON_UNESCAPED_UNICODE));

echo $failures === 0 ? "EDS integration passed\n" : "EDS integration: $failures failed\n";
exit($failures === 0 ? 0 : 1);
