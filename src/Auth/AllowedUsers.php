<?php
declare(strict_types=1);

namespace Customs\Auth;

/** Who may log in with an EDS: the BIN of the organization together with the IIN of the person. */
interface AllowedUsers
{
    public function isAllowed(string $bin, string $iin): bool;
}
