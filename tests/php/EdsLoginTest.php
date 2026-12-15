<?php
declare(strict_types=1);

use Customs\Auth\AuthSessionStore;
use Customs\Auth\EdsFailure;
use Customs\Config;
use Customs\Http\AuthController;
use Customs\Storage\SessionStore;

/** A login page in a fresh runtime with one allowed pair; $sign turns challenge data into the "signature". */
final class EdsBrowser
{
    public string $body = '{}';
    public Config $config;
    public SessionStore $store;
    private array $cookies = [];

    public function __construct(public ?FakeEdsVerifier $verifier, string $allowed = "123456789021;123456789012\n", array $eds = [])
    {
        $root = sys_get_temp_dir() . '/customs-eds-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/allowed_users.txt', $allowed);
        $this->config = new Config(['runtime_dir' => $root . '/runtime', 'auth' => ['allowed_users_file' => $root . '/allowed_users.txt', 'eds' => $eds]]);
        $this->store = new SessionStore($this->config);
    }

    public function call(string $method, string $path, array $body = [], ?string $csrf = null): array
    {
        $this->body = json_encode($body === [] ? new stdClass() : $body, JSON_THROW_ON_ERROR);
        return withRequest($this->cookies, $csrf === null ? [] : ['HTTP_X_CSRF_TOKEN' => $csrf], function () use ($method, $path): array {
            try { return (new AuthController($this->config, $this->store, $this->verifier, fn(): string => $this->body))->handle($method, $path); }
            finally { $this->cookies = $_COOKIE; }
        });
    }

    /** Opens the login page, takes a challenge, signs it with $sign and logs in. */
    public function login(?callable $sign = null, array $extra = []): array
    {
        $me = $this->call('GET', '/api/auth/me');
        $challenge = $this->call('POST', '/api/auth/eds/challenge', [], $me['csrfToken']);
        $cms = ($sign ?? fn(string $data): string => FakeEdsVerifier::sign($data))($challenge['data']);
        return $this->call('POST', '/api/auth/eds/login', ['challengeId' => $challenge['challengeId'], 'cms' => $cms] + $extra, $me['csrfToken']);
    }

    public function authToken(): ?string { return $this->cookies['customs_auth'] ?? null; }
}

function edsMessage(callable $action): array
{
    try { $action(); } catch (Customs\Http\ApiError $error) { return [$error->errorCode, $error->getMessage(), $error->status]; }
    throw new RuntimeException('Expected the EDS login to be refused');
}

test('a legal entity of the allowed users file logs in with identity from the certificate only', function (): void {
    $browser = new EdsBrowser(FakeEdsVerifier::legalEntity());
    $login = $browser->login(null, ['iin' => '999999999999', 'bin' => '888888888888', 'fullName' => 'Подмена']);
    same(true, $login['authenticated']);
    same(['eds', 'user', '123456789012', '123456789021', 'ТЕСТОВ ТЕСТ ТЕСТОВИЧ', 'АО "ТЕСТ"'], [$login['method'], $login['role'], $login['iin'], $login['bin'], $login['fullName'], $login['organization']]);
    $state = (new AuthSessionStore($browser->config))->find($browser->authToken());
    same(['123456789012', '123456789021'], [$state['iin'], $state['bin']]);
});

test('a pair missing from the file, a missing file and other IIN of the BIN are refused with one message', function (): void {
    $message = ['EDS_NOT_ALLOWED', 'У вас нет доступа к системе. Обратитесь к администратору', 403];
    same($message, edsMessage(fn() => (new EdsBrowser(FakeEdsVerifier::legalEntity(), "123456789021;000000000000\n"))->login()));
    $browser = new EdsBrowser(FakeEdsVerifier::legalEntity());
    unlink($browser->config->auth()['allowed_users_file']);
    same($message, edsMessage(fn() => $browser->login()));
});

test('individual and information system certificates need the key of an organization', function (): void {
    $message = ['EDS_NOT_LEGAL_ENTITY', 'Нужна ЭЦП юридического лица. Выберите ключ организации', 401];
    same($message, edsMessage(fn() => (new EdsBrowser(FakeEdsVerifier::legalEntity(['extendedKeyUsage' => ['1.3.6.1.5.5.7.3.2', '1.2.398.3.3.4.1.1']])))->login()));
    same($message, edsMessage(fn() => (new EdsBrowser(FakeEdsVerifier::legalEntity(['iin' => null, 'extendedKeyUsage' => ['1.2.398.3.3.4.1.2', '1.2.398.3.3.4.1.2.6']])))->login()));
    same($message, edsMessage(fn() => (new EdsBrowser(FakeEdsVerifier::legalEntity(['bin' => 'OU=BIN12345'])))->login()));
});

test('failed checks give plain messages without library details', function (): void {
    $cases = [
        [EdsFailure::SIGNATURE, ['EDS_SIGNATURE', 'Подпись не прошла проверку', 401]],
        [EdsFailure::VALIDITY, ['EDS_CERT_VALIDITY', 'Срок действия сертификата истёк или ещё не начался', 401]],
        [EdsFailure::ISSUER, ['EDS_CERT_ISSUER', 'Сертификат не выдан НУЦ РК', 401]],
        [EdsFailure::UNAVAILABLE, ['EDS_UNAVAILABLE', 'Вход по ЭЦП временно недоступен. Попробуйте позже или обратитесь к администратору', 503]],
    ];
    $log = ini_set('error_log', sys_get_temp_dir() . '/customs-eds-log-' . bin2hex(random_bytes(4)) . '.txt');
    try { foreach ($cases as [$reason, $expected]) same($expected, edsMessage(fn() => (new EdsBrowser(FakeEdsVerifier::failing($reason)))->login())); }
    finally { ini_set('error_log', (string) $log); }
    same(['EDS_SIGNATURE', 'Подпись не прошла проверку', 401], edsMessage(fn() => (new EdsBrowser(FakeEdsVerifier::legalEntity()))->login(fn(string $data): string => FakeEdsVerifier::sign(base64_encode('other data')))));
});

test('a challenge is single-use: the same signature cannot log in twice', function (): void {
    $browser = new EdsBrowser(FakeEdsVerifier::legalEntity());
    $me = $browser->call('GET', '/api/auth/me');
    $challenge = $browser->call('POST', '/api/auth/eds/challenge', [], $me['csrfToken']);
    $body = ['challengeId' => $challenge['challengeId'], 'cms' => FakeEdsVerifier::sign($challenge['data'])];
    $browser->call('POST', '/api/auth/eds/login', $body, $me['csrfToken']);
    $form = $browser->call('GET', '/api/auth/me');
    same(['EDS_CHALLENGE_USED', 'Запрос на вход уже использован. Нажмите «Войти с помощью ЭЦП» ещё раз', 401], edsMessage(fn() => $browser->call('POST', '/api/auth/eds/login', $body, $form['csrfToken'])));
});

test('EDS routes work without a login but need the CSRF token, and are unavailable when switched off', function (): void {
    $browser = new EdsBrowser(FakeEdsVerifier::legalEntity());
    $browser->call('GET', '/api/auth/me');
    errorCode('CSRF_INVALID', fn() => $browser->call('POST', '/api/auth/eds/challenge'));
    errorCode('CSRF_INVALID', fn() => $browser->call('POST', '/api/auth/eds/login', ['challengeId' => str_repeat('a', 32), 'cms' => 'x'], 'wrong'));
    $off = new EdsBrowser(null, eds: ['enabled' => false]);
    $me = $off->call('GET', '/api/auth/me');
    errorCode('EDS_UNAVAILABLE', fn() => $off->call('POST', '/api/auth/eds/challenge', [], $me['csrfToken']));
});

test('failed EDS attempts count towards the attempt limit', function (): void {
    $browser = new EdsBrowser(FakeEdsVerifier::failing(EdsFailure::SIGNATURE));
    for ($i = 0; $i < 5; $i++) errorCode('EDS_SIGNATURE', fn() => $browser->login());
    errorCode('AUTH_THROTTLED', fn() => $browser->login());
});
