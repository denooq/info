<?php
declare(strict_types=1);

use Customs\Auth\EdsFailure;
use Customs\Auth\EdsVerifier;

/**
 * Tests only: a "signature" is "signed:<data>" and the subject is given in advance. It lives under tests/
 * and is never loaded by the application, so it cannot bypass the EDS check on a server.
 */
final class FakeEdsVerifier implements EdsVerifier
{
    public int $calls = 0;

    public function __construct(private array $subject = [], private ?string $failure = null) {}

    public static function legalEntity(array $overrides = []): self
    {
        return new self($overrides + ['iin' => 'serialNumber=IIN123456789012', 'bin' => 'OU=BIN123456789021', 'commonName' => 'ТЕСТОВ ТЕСТ', 'givenName' => 'ТЕСТОВИЧ', 'organization' => 'АО "ТЕСТ"', 'extendedKeyUsage' => ['1.3.6.1.5.5.7.3.2', '1.2.398.3.3.4.1.2', '1.2.398.3.3.4.1.2.5']]);
    }

    public static function failing(string $reason): self { return new self([], $reason); }

    public static function sign(string $dataBase64): string { return base64_encode('signed:' . $dataBase64); }

    public function verify(string $dataBase64, string $cmsBase64): array
    {
        $this->calls++;
        if ($this->failure !== null) throw new EdsFailure($this->failure, 'fake library error 0x08F00042');
        if (!hash_equals(self::sign($dataBase64), $cmsBase64)) throw new EdsFailure(EdsFailure::SIGNATURE, 'fake signature mismatch');
        return $this->subject;
    }
}
