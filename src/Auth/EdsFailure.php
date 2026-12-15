<?php
declare(strict_types=1);

namespace Customs\Auth;

/** Why an EDS check did not pass; the technical cause never reaches the browser. */
final class EdsFailure extends \RuntimeException
{
    public const SIGNATURE = 'SIGNATURE';
    public const VALIDITY = 'VALIDITY';
    public const ISSUER = 'ISSUER';
    public const UNAVAILABLE = 'UNAVAILABLE';

    public function __construct(public readonly string $reason, string $technical = '')
    {
        parent::__construct($technical === '' ? $reason : $technical);
    }
}
