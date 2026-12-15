<?php
declare(strict_types=1);

namespace Customs\Auth;

/**
 * Lines "BIN;IIN" (12 digits each, leading zeros count) in a private text file, read on every login,
 * so an edit takes effect without a restart. No file means nobody may log in with an EDS.
 */
final class FileAllowedUsers implements AllowedUsers
{
    public function __construct(private readonly string $path) {}

    public function isAllowed(string $bin, string $iin): bool
    {
        if (!preg_match('/^\d{12}$/D', $bin) || !preg_match('/^\d{12}$/D', $iin)) return false;
        if (!is_file($this->path) || is_link($this->path)) return false;
        $lines = @file($this->path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) return false;
        $wanted = $bin . ';' . $iin;
        foreach ($lines as $line) {
            $line = trim($line, " \t\r\n\0\x0B\u{FEFF}");
            if (preg_match('/^\d{12};\d{12}$/D', $line) && hash_equals($line, $wanted)) return true;
        }
        return false;
    }
}
