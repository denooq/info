<?php
declare(strict_types=1);
namespace Customs\Domain;

/**
 * Graph 54 is not shown on the data tabs: it is filled automatically. The person who fills the DT is the user signed in
 * with the EDS (prod: profile of the user and the company). The date of the DT is the calculation date; the place
 * comes from the documents.
 */
final class Graph54
{
    /** Name and IIN of an EDS login go to an empty graph 54 and to the Keden header; a password login changes nothing. */
    public static function fromLogin(array $draft, array $login): array
    {
        if (($login['method'] ?? null) !== 'eds') return $draft;
        $iin = $login['iin'] ?? null;
        if (is_string($iin) && preg_match('/^\d{12}$/D', $iin)) $draft['keden']['personId'] ??= $iin;
        $parts = preg_split('/\s+/u', trim((string) ($login['fullName'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $d = $draft['declaration'];
        if ($parts === [] || !Conditions::missing($d['signatoryLastName'] ?? null) || !Conditions::missing($d['signatoryFirstName'] ?? null)) return $draft;
        $names = ['signatoryLastName' => $parts[0], 'signatoryFirstName' => $parts[1] ?? null, 'signatoryMiddleName' => isset($parts[2]) ? implode(' ', array_slice($parts, 2)) : null];
        foreach ($names as $key => $value) {
            $draft['declaration'][$key] = $value;
            $draft['fieldStates']['declaration/_/' . $key] = DeclarationDate::meta('profile');
        }
        return $draft;
    }
}
