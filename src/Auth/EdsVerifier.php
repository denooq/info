<?php
declare(strict_types=1);

namespace Customs\Auth;

/**
 * Verifies a detached CMS signature over $dataBase64 with the NUC crypto provider and returns
 * the signer certificate's subject. Implementations never trust identity data sent by the client.
 */
interface EdsVerifier
{
    /**
     * @return array{iin: ?string, bin: ?string, commonName: ?string, givenName: ?string, organization: ?string, extendedKeyUsage: list<string>}
     * @throws EdsFailure when the signature, chain or validity period does not pass, or the provider is unavailable
     */
    public function verify(string $dataBase64, string $cmsBase64): array;
}
