<?php
declare(strict_types=1);

use Customs\Auth\LoginThrottle;
use Customs\Config;

function throttleFixture(Closure $clock): LoginThrottle
{
    return new LoginThrottle(new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-throttle-' . bin2hex(random_bytes(6))]), $clock);
}

test('five failures within 15 minutes lock the key for 15 minutes', function (): void {
    $now = 1_000_000; $throttle = throttleFixture(function () use (&$now): int { return $now; });
    $keys = ['ip:10.0.0.1'];
    for ($i = 0; $i < 4; $i++) { $throttle->assertAllowed($keys); $throttle->recordFailure($keys); $now += 60; }
    $throttle->assertAllowed($keys);
    $throttle->recordFailure($keys);
    errorCode('AUTH_THROTTLED', fn() => $throttle->assertAllowed($keys));
    $now += 899;
    errorCode('AUTH_THROTTLED', fn() => $throttle->assertAllowed($keys));
    $now += 1;
    $throttle->assertAllowed($keys);
});

test('failures older than the window do not count and keys are independent', function (): void {
    $now = 1_000_000; $throttle = throttleFixture(function () use (&$now): int { return $now; });
    for ($i = 0; $i < 4; $i++) $throttle->recordFailure(['login:admin']);
    $now += 901;
    $throttle->recordFailure(['login:admin']);
    $throttle->assertAllowed(['login:admin']);
    for ($i = 0; $i < 5; $i++) $throttle->recordFailure(['ip:10.0.0.2']);
    errorCode('AUTH_THROTTLED', fn() => $throttle->assertAllowed(['login:admin', 'ip:10.0.0.2']));
    $throttle->assertAllowed(['login:admin', 'ip:10.0.0.3']);
});

test('the throttle message names the wait time', function (): void {
    $throttle = throttleFixture(fn(): int => 1_000_000);
    for ($i = 0; $i < 5; $i++) $throttle->recordFailure(['ip:x']);
    try { $throttle->assertAllowed(['ip:x']); throw new RuntimeException('expected lock'); }
    catch (Customs\Http\ApiError $error) { same('Слишком много попыток входа. Повторите через 15 минут.', $error->getMessage()); same(429, $error->status); }
});

test('cleanup removes stale entries only', function (): void {
    $now = 1_000_000; $throttle = throttleFixture(function () use (&$now): int { return $now; });
    $throttle->recordFailure(['ip:old']);
    $now += 600; $throttle->recordFailure(['ip:new']);
    $now += 400;
    same(1, $throttle->cleanup());
});
