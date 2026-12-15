<?php
declare(strict_types=1);

namespace Customs\Auth;

use Closure;
use Customs\Config;
use Customs\Storage\SessionStore;

/** Scheduled cleanup of login data: ended logins, used or expired challenges, old throttle entries and orphaned document sessions. */
final class Cleanup
{
    public static function run(Config $config, SessionStore $documents, ?Closure $clock = null): array
    {
        $clock ??= fn(): int => $documents->now();
        $sessions = new AuthSessionStore($config, $clock);
        $logins = $sessions->cleanupExpired();
        // Document sessions live no longer than their login: after midnight or logout they go too.
        $result = $documents->cleanupExpired($sessions->activeIds());
        $result['logins'] = count($logins['removed']);
        $result['challenges'] = (new ChallengeStore($config, $clock))->cleanup();
        $result['throttle'] = (new LoginThrottle($config, $clock))->cleanup();
        $result['errors'] += $logins['errors'];
        return $result;
    }
}
