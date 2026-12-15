<?php
declare(strict_types=1);

namespace Customs\Auth;

use Customs\Config;
use Customs\Http\ApiError;

/** Private directories under runtime/auth and atomic JSON files; no database is involved. */
final class Storage
{
    public static function directory(Config $config, string $name): string
    {
        $root = $config->get('runtime_dir');
        foreach (['auth', 'auth/' . $name] as $relative) {
            $path = $root . '/' . $relative;
            if (is_link($path)) throw new ApiError('STORAGE_ERROR', 'Недопустимый каталог входа.', 503);
            if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) throw new ApiError('STORAGE_ERROR', 'Не удалось подготовить хранилище входа.', 503);
        }
        $resolved = realpath($root . '/auth/' . $name);
        if ($resolved === false || !Config::inside($resolved, $root)) throw new ApiError('STORAGE_ERROR', 'Недопустимый каталог входа.', 503);
        return $resolved;
    }

    /** Write to a temporary file and rename it over the target, so readers never see a partial file. */
    public static function writeJson(string $path, array $data): void
    {
        $temporary = dirname($path) . '/' . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)) {
            @unlink($temporary);
            throw new ApiError('STORAGE_ERROR', 'Не удалось сохранить данные входа.', 503);
        }
        @chmod($temporary, 0600);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            if (@rename($temporary, $path)) return;
            if (PHP_OS_FAMILY !== 'Windows') break;
            usleep(20_000 * ($attempt + 1));
        }
        @unlink($temporary);
        throw new ApiError('STORAGE_ERROR', 'Не удалось сохранить данные входа.', 503);
    }
}
