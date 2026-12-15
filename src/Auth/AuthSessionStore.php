<?php
declare(strict_types=1);

namespace Customs\Auth;

use Closure;
use Customs\Config;
use Customs\Http\ApiError;

/**
 * Login sessions in runtime/auth/sessions/<sha256(token)>.json. The cookie carries the token only;
 * a login always issues a new token, and a session ends at 23:59:59 of its day (Kazakhstan time).
 */
final class AuthSessionStore
{
    public const TIMEZONE = 'Asia/Qyzylorda';
    private string $root;

    public function __construct(Config $config, private readonly ?Closure $clock = null)
    {
        $this->root = Storage::directory($config, 'sessions');
    }

    public function now(): int { return $this->clock === null ? time() : ($this->clock)(); }

    /** First moment after 23:59:59 of the day that contains $timestamp, Kazakhstan time. */
    public static function endOfDay(int $timestamp): int
    {
        $day = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(self::TIMEZONE))->setTime(23, 59, 59);
        return $day->getTimestamp() + 1;
    }

    /** Anonymous session: binds the login form's CSRF token and EDS challenges to this browser. */
    public function createAnonymous(): array
    {
        $now = $this->now();
        return $this->write(['authenticated' => false, 'createdAt' => $now, 'expiresAt' => self::endOfDay($now)]);
    }

    /** Successful login: a new token replaces the previous session, which stops being accepted. */
    public function login(?string $previousToken, array $user): array
    {
        $now = $this->now();
        $created = $this->write($user + ['authenticated' => true, 'authenticatedAt' => $now, 'lastActivityAt' => $now, 'createdAt' => $now, 'expiresAt' => self::endOfDay($now)]);
        if ($previousToken !== null && self::validToken($previousToken)) $this->delete(hash('sha256', $previousToken));
        return $created;
    }

    /** The session behind a cookie, or null when the cookie is missing, unknown or expired. */
    public function find(?string $token): ?array
    {
        if ($token === null || !self::validToken($token)) return null;
        $state = $this->readFile(hash('sha256', $token));
        if ($state === null || $this->now() >= $state['expiresAt']) return null;
        return $state;
    }

    /** True when the cookie names a logged-in session that has already ended (AUTH_EXPIRED rather than AUTH_REQUIRED). */
    public function expiredLogin(?string $token): bool
    {
        if ($token === null || !self::validToken($token)) return false;
        $state = $this->readFile(hash('sha256', $token));
        return $state !== null && ($state['authenticated'] ?? false) === true && $this->now() >= $state['expiresAt'];
    }

    /** Records activity at most once a minute; activity never extends the session. */
    public function touch(array $state): array
    {
        $now = $this->now();
        if (($state['authenticated'] ?? false) !== true || $now - (int) ($state['lastActivityAt'] ?? 0) < 60) return $state;
        $state['lastActivityAt'] = $now;
        $this->publish($state);
        return $state;
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) return;
        $path = $this->root . '/' . $id . '.json';
        if (is_file($path) && !is_link($path)) @unlink($path);
    }

    /** Removes ended sessions; returns the ids of logged-in sessions removed so their documents can go too. */
    public function cleanupExpired(): array
    {
        $removed = []; $errors = 0;
        foreach (glob($this->root . '/*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            if (!preg_match('/^[a-f0-9]{64}$/D', $id) || is_link($path)) continue;
            $state = $this->readFile($id);
            $expired = $state === null ? $this->now() >= filemtime($path) + 86400 : $this->now() >= $state['expiresAt'];
            if (!$expired) continue;
            if (@unlink($path)) $removed[] = $id; else $errors++;
        }
        foreach (glob($this->root . '/*.tmp') ?: [] as $path) if ($this->now() - filemtime($path) > 3600) @unlink($path);
        return ['removed' => $removed, 'errors' => $errors];
    }

    /** Ids of sessions that are still valid; document sessions owned by any other id are orphans. */
    public function activeIds(): array
    {
        $ids = [];
        foreach (glob($this->root . '/*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            $state = preg_match('/^[a-f0-9]{64}$/D', $id) ? $this->readFile($id) : null;
            if ($state !== null && $this->now() < $state['expiresAt']) $ids[] = $id;
        }
        return $ids;
    }

    /** What the browser may see about the current login. */
    public static function publicView(array $state): array
    {
        $view = ['authenticated' => ($state['authenticated'] ?? false) === true, 'csrfToken' => $state['csrfToken'], 'expiresAt' => $state['expiresAt']];
        if (!$view['authenticated']) return $view;
        $view['method'] = $state['method'];
        $view['role'] = $state['role'];
        foreach (['login', 'iin', 'bin', 'fullName', 'organization'] as $key) if (isset($state[$key])) $view[$key] = $state[$key];
        return $view;
    }

    private static function validToken(string $token): bool { return (bool) preg_match('/^[a-f0-9]{64}$/D', $token); }

    private function write(array $state): array
    {
        $token = bin2hex(random_bytes(32));
        $state['id'] = hash('sha256', $token);
        $state['csrfToken'] = bin2hex(random_bytes(24));
        $this->publish($state);
        return ['token' => $token, 'state' => $state];
    }

    private function publish(array $state): void
    {
        Storage::writeJson($this->root . '/' . $state['id'] . '.json', $state);
    }

    private function readFile(string $id): ?array
    {
        $path = $this->root . '/' . $id . '.json';
        if (!is_file($path) || is_link($path)) return null;
        $state = json_decode((string) @file_get_contents($path), true);
        if (!is_array($state) || ($state['id'] ?? null) !== $id || !is_int($state['expiresAt'] ?? null) || !is_string($state['csrfToken'] ?? null)) return null;
        return $state;
    }
}
