<?php
declare(strict_types=1);

use Customs\Auth\ChallengeStore;
use Customs\Config;

function challengeFixture(Closure $clock, ?Config $config = null): ChallengeStore
{
    return new ChallengeStore($config ?? new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-challenge-' . bin2hex(random_bytes(6))]), $clock);
}

test('a challenge carries 32 random bytes, LOGIN, the domain and a 120 second term', function (): void {
    $store = challengeFixture(fn(): int => 1_000_000);
    $challenge = $store->issue('session-a', 'example.kz');
    same(32, strlen(base64_decode($challenge['data'], true)));
    same(['LOGIN', 'example.kz', 1_000_000, 1_000_120], [$challenge['action'], $challenge['domain'], $challenge['issuedAt'], $challenge['expiresAt']]);
    same($challenge['data'], $store->consume($challenge['id'], 'session-a')['data']);
});

test('an expired, repeated or foreign challenge is refused', function (): void {
    $now = 1_000_000; $store = challengeFixture(function () use (&$now): int { return $now; });
    $late = $store->issue('session-a', 'example.kz');
    $now += 121;
    errorCode('EDS_CHALLENGE_EXPIRED', fn() => $store->consume($late['id'], 'session-a'));
    $used = $store->issue('session-a', 'example.kz');
    $store->consume($used['id'], 'session-a');
    errorCode('EDS_CHALLENGE_USED', fn() => $store->consume($used['id'], 'session-a'));
    $foreign = $store->issue('session-a', 'example.kz');
    errorCode('EDS_CHALLENGE_UNKNOWN', fn() => $store->consume($foreign['id'], 'session-b'));
    errorCode('EDS_CHALLENGE_UNKNOWN', fn() => $store->consume('not-an-id', 'session-a'));
    errorCode('EDS_CHALLENGE_UNKNOWN', fn() => $store->consume(str_repeat('a', 32), 'session-a'));
});

test('of two attempts with one challenge only the first is accepted', function (): void {
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-challenge-' . bin2hex(random_bytes(6))]);
    $first = challengeFixture(fn(): int => 1_000_000, $config); $second = challengeFixture(fn(): int => 1_000_000, $config);
    $challenge = $first->issue('session-a', 'example.kz');
    $first->consume($challenge['id'], 'session-a');
    errorCode('EDS_CHALLENGE_USED', fn() => $second->consume($challenge['id'], 'session-a'));
});

test('a new challenge replaces the earlier one of the session and cleanup removes expired files', function (): void {
    $now = 1_000_000; $store = challengeFixture(function () use (&$now): int { return $now; });
    $old = $store->issue('session-a', 'example.kz');
    $other = $store->issue('session-b', 'example.kz');
    $new = $store->issue('session-a', 'example.kz');
    errorCode('EDS_CHALLENGE_UNKNOWN', fn() => $store->consume($old['id'], 'session-a'));
    $store->consume($new['id'], 'session-a');
    same(0, $store->cleanup());
    $now += 120;
    same(2, $store->cleanup());
    errorCode('EDS_CHALLENGE_UNKNOWN', fn() => $store->consume($other['id'], 'session-b'));
});
