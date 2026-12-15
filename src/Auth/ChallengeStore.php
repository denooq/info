<?php
declare(strict_types=1);

namespace Customs\Auth;

use Closure;
use Customs\Config;
use Customs\Http\ApiError;

/**
 * One-time signing requests for the EDS login in runtime/auth/challenges/<id>.json.
 * A request is consumed by renaming the file, so of two parallel attempts only one gets it.
 */
final class ChallengeStore
{
    public const TTL = 120;
    public const ACTION = 'LOGIN';
    private string $root;

    public function __construct(Config $config, private readonly ?Closure $clock = null)
    {
        $this->root = Storage::directory($config, 'challenges');
    }

    /** A new request for the login session; earlier requests of that session stop being accepted. */
    public function issue(string $authSessionId, string $domain): array
    {
        $this->removeWhere(fn(?array $entry): bool => ($entry['authSessionId'] ?? null) === $authSessionId);
        $now = $this->now();
        $challenge = ['id' => bin2hex(random_bytes(16)), 'authSessionId' => $authSessionId, 'data' => base64_encode(random_bytes(32)), 'action' => self::ACTION, 'domain' => $domain, 'issuedAt' => $now, 'expiresAt' => $now + self::TTL];
        Storage::writeJson($this->root . '/' . $challenge['id'] . '.json', $challenge);
        return $challenge;
    }

    /** Take the request out of the store; it is never accepted again, whatever the outcome of the login. */
    public function consume(string $id, string $authSessionId): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw self::unknown();
        $path = $this->root . '/' . $id . '.json';
        $used = $this->root . '/' . $id . '.used';
        if (!is_file($path) || is_link($path)) throw is_file($used) ? self::replayed() : self::unknown();
        if (!@rename($path, $used)) throw self::replayed();
        // The .used file stays until cleanup, so a repeated attempt is told the request was already used.
        $challenge = json_decode((string) @file_get_contents($used), true);
        if (!is_array($challenge) || !hash_equals((string) ($challenge['authSessionId'] ?? ''), $authSessionId) || ($challenge['action'] ?? null) !== self::ACTION) throw self::unknown();
        if ($this->now() >= (int) ($challenge['expiresAt'] ?? 0)) throw new ApiError('EDS_CHALLENGE_EXPIRED', 'Время на подпись истекло. Нажмите «Войти с помощью ЭЦП» ещё раз', 401);
        return $challenge;
    }

    /** Expired requests and leftovers of consumed ones. */
    public function cleanup(): int
    {
        $now = $this->now();
        $removed = 0;
        foreach ([...(glob($this->root . '/*.json') ?: []), ...(glob($this->root . '/*.used') ?: [])] as $path) {
            if (is_link($path)) continue;
            $entry = json_decode((string) @file_get_contents($path), true);
            if ($now >= (int) (is_array($entry) ? ($entry['expiresAt'] ?? 0) : 0) && @unlink($path)) $removed++;
        }
        return $removed;
    }

    private function removeWhere(callable $match): void
    {
        foreach (glob($this->root . '/*.json') ?: [] as $path) {
            if (is_link($path)) continue;
            $entry = json_decode((string) @file_get_contents($path), true);
            if ($match(is_array($entry) ? $entry : null)) @unlink($path);
        }
    }

    private function now(): int { return $this->clock === null ? time() : ($this->clock)(); }

    private static function unknown(): ApiError { return new ApiError('EDS_CHALLENGE_UNKNOWN', 'Запрос на вход не найден. Нажмите «Войти с помощью ЭЦП» ещё раз', 401); }

    private static function replayed(): ApiError { return new ApiError('EDS_CHALLENGE_USED', 'Запрос на вход уже использован. Нажмите «Войти с помощью ЭЦП» ещё раз', 401); }
}
