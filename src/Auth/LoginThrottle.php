<?php
declare(strict_types=1);

namespace Customs\Auth;

use Closure;
use Customs\Config;
use Customs\Http\ApiError;

/**
 * Failed login attempts per key (ip:<address>, login:<name>, eds:<BIN;IIN>) in runtime/auth/throttle.
 * max_failures within window locks the key for lock seconds; the lock is checked before credentials.
 */
final class LoginThrottle
{
    private string $root;
    private array $limits;

    public function __construct(Config $config, private readonly ?Closure $clock = null)
    {
        $this->root = Storage::directory($config, 'throttle');
        $this->limits = $config->auth()['throttle'];
    }

    /** @param list<string> $keys */
    public function assertAllowed(array $keys): void
    {
        foreach ($keys as $key) {
            if (($this->load($key)['lockedUntil'] ?? 0) > $this->now()) {
                $minutes = (int) ceil($this->limits['lock'] / 60);
                throw new ApiError('AUTH_THROTTLED', "Слишком много попыток входа. Повторите через $minutes минут.", 429);
            }
        }
    }

    /** @param list<string> $keys */
    public function recordFailure(array $keys): void
    {
        $now = $this->now();
        foreach ($keys as $key) {
            $path = $this->path($key);
            $handle = @fopen($path, 'c+b');
            if ($handle === false) continue;
            try {
                if (!flock($handle, LOCK_EX)) continue;
                $entry = json_decode((string) stream_get_contents($handle), true);
                $failures = array_values(array_filter(is_array($entry['failures'] ?? null) ? $entry['failures'] : [], fn($time) => is_int($time) && $time > $now - $this->limits['window']));
                $failures[] = $now;
                $lockedUntil = (int) ($entry['lockedUntil'] ?? 0);
                if (count($failures) >= $this->limits['max_failures']) { $lockedUntil = $now + $this->limits['lock']; $failures = []; }
                $json = json_encode(['failures' => $failures, 'lockedUntil' => $lockedUntil], JSON_THROW_ON_ERROR);
                ftruncate($handle, 0); rewind($handle); fwrite($handle, $json); fflush($handle);
            } finally { flock($handle, LOCK_UN); fclose($handle); }
        }
    }

    /** Drops entries whose failures and lock have both run out. */
    public function cleanup(): int
    {
        $removed = 0;
        foreach (glob($this->root . '/*.json') ?: [] as $path) {
            if (is_link($path)) continue;
            $entry = json_decode((string) @file_get_contents($path), true);
            $last = max([0, (int) ($entry['lockedUntil'] ?? 0), ...array_filter(is_array($entry['failures'] ?? null) ? $entry['failures'] : [], 'is_int')]);
            if ($last <= $this->now() - $this->limits['window'] && @unlink($path)) $removed++;
        }
        return $removed;
    }

    private function now(): int { return $this->clock === null ? time() : ($this->clock)(); }

    private function load(string $key): array
    {
        $entry = json_decode((string) @file_get_contents($this->path($key)), true);
        return is_array($entry) ? $entry : [];
    }

    private function path(string $key): string { return $this->root . '/' . hash('sha256', $key) . '.json'; }
}
