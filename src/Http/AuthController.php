<?php
declare(strict_types=1);

namespace Customs\Http;

use Customs\Auth\AuthService;
use Customs\Auth\AuthSessionStore;
use Customs\Auth\ChallengeStore;
use Customs\Auth\EdsVerifier;
use Customs\Auth\FileAllowedUsers;
use Customs\Auth\KalkanEdsVerifier;
use Customs\Auth\LoginThrottle;
use Customs\Config;
use Customs\Storage\SessionStore;

/** /api/auth/* and the single access check every other API route goes through. */
final class AuthController
{
    public const COOKIE = 'customs_auth';
    /** Work routes open to a role subset; any path not listed is open to every logged-in role. */
    private const RESTRICTED = [];

    private AuthSessionStore $sessions;
    private AuthService $service;
    private ChallengeStore $challenges;

    /** @param ?\Closure(): string $requestBody raw request body; tests pass one, HTTP reads php://input */
    public function __construct(private readonly Config $config, private readonly SessionStore $store, private readonly ?EdsVerifier $edsVerifier = null, private readonly ?\Closure $requestBody = null)
    {
        $this->sessions = new AuthSessionStore($config, fn(): int => $store->now());
        $clock = fn(): int => $store->now();
        $this->challenges = new ChallengeStore($config, $clock);
        $this->service = new AuthService($config, $this->sessions, new LoginThrottle($config, $clock), $this->challenges, new FileAllowedUsers($config->auth()['allowed_users_file']));
    }

    public function handle(string $method, string $path): array
    {
        if ($method === 'GET' && $path === '/api/auth/me') return $this->me();
        if ($method === 'POST' && $path === '/api/auth/login') {
            $current = $this->currentForForm();
            $body = $this->body();
            if (!is_string($body['login'] ?? null) || !is_string($body['password'] ?? null)) throw new ApiError('AUTH_REQUEST', 'Введите логин и пароль.', 422);
            $login = $this->service->loginAdmin($body['login'], $body['password'], $this->cookie(), self::remoteAddress());
            return $this->started($login, $current);
        }
        if ($method === 'POST' && $path === '/api/auth/eds/challenge') {
            $current = $this->currentForForm();
            $this->verifier();
            $challenge = $this->challenges->issue($current['id'], self::domain());
            return ['challengeId' => $challenge['id'], 'data' => $challenge['data'], 'expiresAt' => $challenge['expiresAt']];
        }
        if ($method === 'POST' && $path === '/api/auth/eds/login') {
            $current = $this->currentForForm();
            $body = $this->body();
            // Only the challenge id and the signature are taken; identity fields of the request are ignored.
            if (!is_string($body['challengeId'] ?? null) || !is_string($body['cms'] ?? null) || $body['cms'] === '') throw new ApiError('AUTH_REQUEST', 'Подпись не получена. Повторите вход.', 422);
            $login = $this->service->loginEds($body['challengeId'], $body['cms'], $current, $this->cookie(), $this->verifier(), self::remoteAddress());
            return $this->started($login, $current);
        }
        if ($method === 'POST' && $path === '/api/auth/logout') {
            $current = $this->sessions->find($this->cookie());
            if ($current !== null) {
                $this->csrf($current);
                $this->store->deleteOwnedBy($current['id']);
                $this->sessions->delete($current['id']);
            }
            $this->setCookie(self::COOKIE, '', 1);
            $this->setCookie('customs_session', '', 1);
            return ['authenticated' => false];
        }
        throw new ApiError('NOT_FOUND', 'Операция API не найдена.', 404);
    }

    /** The current login for a work route: 401 without one, 403 for a role the route is closed to. */
    public function requireLogin(string $method, string $path): array
    {
        $token = $this->cookie();
        $state = $this->sessions->find($token);
        if ($state === null || ($state['authenticated'] ?? false) !== true) {
            if ($this->sessions->expiredLogin($token)) throw new ApiError('AUTH_EXPIRED', 'Сессия завершена. Войдите снова.', 401);
            throw new ApiError('AUTH_REQUIRED', 'Войдите в систему.', 401);
        }
        foreach (self::RESTRICTED as $prefix => $roles) {
            if (str_starts_with($path, $prefix) && !in_array($state['role'], $roles, true)) throw new ApiError('AUTH_FORBIDDEN', 'Недостаточно прав для этого действия.', 403);
        }
        return $this->sessions->touch($state);
    }

    /** Routes that act before a document session exists (creating one) are protected by the login's CSRF token. */
    public function requireLoginCsrf(array $login): void { $this->csrf($login); }

    private function me(): array
    {
        $token = $this->cookie();
        $state = $this->sessions->find($token);
        $expired = $state === null && $this->sessions->expiredLogin($token);
        if ($state === null) {
            $created = $this->sessions->createAnonymous();
            $this->setCookie(self::COOKIE, $created['token'], $created['state']['expiresAt']);
            $_COOKIE[self::COOKIE] = $created['token'];
            $state = $created['state'];
        }
        return AuthSessionStore::publicView($state) + ($expired ? ['expired' => true] : []);
    }

    /** The login form's session: it must exist and the request must carry its CSRF token. */
    private function currentForForm(): array
    {
        $state = $this->sessions->find($this->cookie());
        if ($state === null) throw new ApiError('AUTH_FORM_EXPIRED', 'Страница входа устарела. Обновите страницу.', 403);
        $this->csrf($state);
        return $state;
    }

    private function started(array $login, array $previous): array
    {
        // A new login never inherits document sessions of the previous one.
        if (($previous['authenticated'] ?? false) === true) $this->store->deleteOwnedBy($previous['id']);
        $this->setCookie(self::COOKIE, $login['token'], $login['state']['expiresAt']);
        $_COOKIE[self::COOKIE] = $login['token'];
        return AuthSessionStore::publicView($login['state']);
    }

    private function csrf(array $state): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || !hash_equals($state['csrfToken'], $token)) throw new ApiError('CSRF_INVALID', 'Обновите страницу перед изменением данных.', 403);
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null) {
            $originHost = parse_url($origin, PHP_URL_HOST);
            $requestHost = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
            if (!is_string($originHost) || !is_string($requestHost) || strcasecmp($originHost, $requestHost) !== 0) throw new ApiError('ORIGIN_INVALID', 'Источник запроса не разрешён.', 403);
        }
    }

    /** The configured crypto provider; with EDS switched off the EDS login is unavailable. */
    private function verifier(): EdsVerifier
    {
        if ($this->edsVerifier !== null) return $this->edsVerifier;
        if (!$this->config->auth()['eds']['enabled']) throw AuthService::unavailable();
        return new KalkanEdsVerifier($this->config);
    }

    private static function domain(): string
    {
        $host = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }

    private function cookie(): ?string
    {
        $value = $_COOKIE[self::COOKIE] ?? null;
        return is_string($value) ? $value : null;
    }

    private function setCookie(string $name, string $value, int $expiresAt): void
    {
        if (PHP_SAPI === 'cli') return;
        setcookie($name, $value, ['expires' => $expiresAt, 'path' => '/', 'secure' => (bool) $this->config->get('secure_cookie'), 'httponly' => true, 'samesite' => 'Strict']);
    }

    /** The socket address only: proxy headers are not trusted for attempt limits or local-only credentials. */
    private static function remoteAddress(): string
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        return is_string($address) ? $address : '';
    }

    private function body(): array
    {
        $raw = $this->requestBody !== null ? ($this->requestBody)() : file_get_contents('php://input', false, null, 0, 65_537);
        if (strlen($raw) > 65_536) throw new ApiError('REQUEST_LIMIT', 'Слишком большой запрос.', 413);
        try { $body = json_decode($raw === '' ? '{}' : $raw, true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new ApiError('JSON_INVALID', 'Неверный JSON запроса.'); }
        if (!is_array($body)) throw new ApiError('JSON_INVALID', 'Ожидается объект JSON.');
        return $body;
    }
}
