<?php
declare(strict_types=1);

namespace Customs\Auth;

use Customs\Config;
use Customs\Http\ApiError;

/** Login flows. Cryptography stays in EdsVerifier; this class only decides who gets a session. */
final class AuthService
{
    /** Hash of "admin" shipped in config/local.example.php: accepted only from this computer. */
    public const EXAMPLE_ADMIN_HASH = '$2y$10$VZJN6Qnc.xXJXAMB7KDTpeMTsw5/qbE8lfvM2IrJ1F2bYF8d98xxa';

    public function __construct(
        private readonly Config $config,
        private readonly AuthSessionStore $sessions,
        private readonly LoginThrottle $throttle,
        private readonly ?ChallengeStore $challenges = null,
        private readonly ?AllowedUsers $allowedUsers = null,
    ) {}

    /** Extended key usage of a legal entity's certificate (any role of the organization). */
    public const LEGAL_ENTITY_EKU = '1.2.398.3.3.4.1.2';

    private const EDS_MESSAGES = [
        EdsFailure::SIGNATURE => ['EDS_SIGNATURE', 'Подпись не прошла проверку'],
        EdsFailure::VALIDITY => ['EDS_CERT_VALIDITY', 'Срок действия сертификата истёк или ещё не начался'],
        EdsFailure::ISSUER => ['EDS_CERT_ISSUER', 'Сертификат не выдан НУЦ РК'],
    ];

    /**
     * EDS login: the one-time challenge of this browser session, the verified signature over it,
     * a legal entity's certificate with IIN and BIN, and the BIN;IIN pair in the allowed users file.
     * Identity comes from the verified certificate only.
     */
    public function loginEds(string $challengeId, string $cms, array $current, ?string $previousToken, EdsVerifier $verifier, string $remoteAddress): array
    {
        $keys = ['ip:' . $remoteAddress];
        $this->throttle->assertAllowed($keys);
        if ($this->challenges === null || $this->allowedUsers === null) throw self::unavailable();
        $challenge = $this->challenges->consume($challengeId, $current['id']);
        try {
            $subject = $verifier->verify($challenge['data'], $cms);
        } catch (EdsFailure $failure) {
            if ($failure->reason === EdsFailure::UNAVAILABLE || !isset(self::EDS_MESSAGES[$failure->reason])) {
                error_log('EDS verification unavailable: ' . $failure->getMessage());
                throw self::unavailable();
            }
            $this->throttle->recordFailure($keys);
            [$code, $message] = self::EDS_MESSAGES[$failure->reason];
            throw new ApiError($code, $message, 401);
        }
        $iin = self::digits($subject['iin'] ?? null, 'IIN');
        $bin = self::digits($subject['bin'] ?? null, 'BIN');
        if ($iin === null || $bin === null || !in_array(self::LEGAL_ENTITY_EKU, $subject['extendedKeyUsage'] ?? [], true)) {
            $this->throttle->recordFailure($keys);
            throw new ApiError('EDS_NOT_LEGAL_ENTITY', 'Нужна ЭЦП юридического лица. Выберите ключ организации', 401);
        }
        $keys[] = 'eds:' . $bin . ';' . $iin;
        $this->throttle->assertAllowed($keys);
        if (!$this->allowedUsers->isAllowed($bin, $iin)) {
            $this->throttle->recordFailure($keys);
            throw new ApiError('EDS_NOT_ALLOWED', 'У вас нет доступа к системе. Обратитесь к администратору', 403);
        }
        $fullName = trim(preg_replace('/\s+/u', ' ', trim((string) ($subject['commonName'] ?? '')) . ' ' . trim((string) ($subject['givenName'] ?? ''))) ?? '');
        return $this->sessions->login($previousToken, [
            'method' => 'eds', 'role' => 'user', 'iin' => $iin, 'bin' => $bin,
            'fullName' => $fullName, 'organization' => trim((string) ($subject['organization'] ?? '')),
        ]);
    }

    public static function unavailable(): ApiError
    {
        return new ApiError('EDS_UNAVAILABLE', 'Вход по ЭЦП временно недоступен. Попробуйте позже или обратитесь к администратору', 503);
    }

    /** "serialNumber=IIN123456789012" or "IIN123456789012" → "123456789012"; anything else is no identifier. */
    private static function digits(mixed $value, string $prefix): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        if (str_contains($value, '=')) $value = trim(substr($value, strrpos($value, '=') + 1));
        if (strncasecmp($value, $prefix, strlen($prefix)) === 0) $value = substr($value, strlen($prefix));
        return preg_match('/^\d{12}$/D', $value) ? $value : null;
    }

    public function loginAdmin(string $login, string $password, ?string $previousToken, string $remoteAddress): array
    {
        $keys = ['ip:' . $remoteAddress, 'login:' . mb_strtolower(trim($login))];
        $this->throttle->assertAllowed($keys);
        $admin = $this->config->auth()['admin'];
        $hash = $admin['password_hash'] ?? self::EXAMPLE_ADMIN_HASH;
        // password_verify runs even for an unknown login, so the answer time does not reveal it.
        $passwordOk = password_verify($password, $hash);
        $loginOk = $admin !== null && hash_equals($admin['login'], $login);
        $exampleOk = !hash_equals(self::EXAMPLE_ADMIN_HASH, $hash) || self::loopback($remoteAddress);
        if (!$passwordOk || !$loginOk || !$exampleOk || strlen($password) > 1024) {
            $this->throttle->recordFailure($keys);
            throw new ApiError('AUTH_INVALID', 'Неверный логин или пароль', 401);
        }
        return $this->sessions->login($previousToken, ['method' => 'password', 'role' => 'admin', 'login' => $admin['login']]);
    }

    public static function loopback(string $address): bool
    {
        return in_array($address, ['127.0.0.1', '::1'], true);
    }
}
