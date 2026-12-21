<?php
declare(strict_types=1);

namespace Customs;

use Customs\Http\ApiError;

final class Config
{
    private array $values;

    public function __construct(array $overrides = [])
    {
        $this->values = array_replace([
            'mistral_api_key' => '',
            'runtime_dir' => sys_get_temp_dir() . '/customs-mvp',
            'session_ttl' => 7200,
            'max_files' => 20,
            'max_file_bytes' => 10 * 1024 * 1024,
            'max_session_bytes' => 50 * 1024 * 1024,
            'max_pages' => 100,
            'max_unpacked_bytes' => 64 * 1024 * 1024,
            'max_runtime_bytes' => 256 * 1024 * 1024,
            'ocr_model' => 'mistral-ocr-4-1',
            'ocr_provider' => 'mistral',
            'mapping_provider' => 'mistral',
            'field_mapping_model' => 'mistral-large-latest',
            'tnved_model' => 'mistral-medium-latest',
            'field_mapping_context_bytes' => 400000,
            'field_mapping_timeout' => 300,
            'http_timeout' => 120,
            'job_lease_seconds' => 360,
            'job_attempts' => 3,
            'secure_cookie' => true,
        ], $overrides);
        $this->values['auth'] = self::authSettings($overrides['auth'] ?? []);
        foreach (['session_ttl','max_files','max_file_bytes','max_session_bytes','max_pages','max_unpacked_bytes','max_runtime_bytes','http_timeout','job_lease_seconds','job_attempts','field_mapping_context_bytes','field_mapping_timeout'] as $key) {
            if (!is_int($this->values[$key]) || $this->values[$key] < 1) {
                throw new ApiError('CONFIG_INVALID', 'Неверный положительный параметр конфигурации: ' . $key, 503);
            }
        }
        if ($this->values['ocr_provider'] !== 'mistral') {
            throw new ApiError('CONFIG_INVALID', 'Неизвестный OCR-провайдер: ' . (string) $this->values['ocr_provider'], 503);
        }
        if ($this->values['mapping_provider'] !== 'mistral') {
            throw new ApiError('CONFIG_INVALID', 'Неизвестный провайдер сопоставления: ' . (string) $this->values['mapping_provider'], 503);
        }
        if ($this->values['job_lease_seconds'] <= $this->values['http_timeout']) {
            throw new ApiError('CONFIG_INVALID', 'Срок аренды задания должен превышать тайм-аут HTTP.', 503);
        }
        $root = (string) $this->values['runtime_dir'];
        if ($root === '' || str_contains($root, "\0")) throw new ApiError('CONFIG_INVALID', 'Неверный временный каталог.', 503);
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new ApiError('RUNTIME_UNWRITABLE', 'Не удалось создать закрытый временный каталог.', 503);
        }
        $resolved = realpath($root);
        $public = realpath(dirname(__DIR__) . '/public');
        if ($resolved === false || $public === false || self::inside($resolved, $public)) {
            throw new ApiError('RUNTIME_PUBLIC', 'Временный каталог должен находиться вне публичного каталога.', 503);
        }
        if (!is_writable($resolved)) throw new ApiError('RUNTIME_UNWRITABLE', 'Временный каталог недоступен для записи.', 503);
        $this->values['runtime_dir'] = $resolved;
    }

    public static function load(): self
    {
        $path = getenv('CUSTOMS_CONFIG_FILE') ?: dirname(__DIR__) . '/config/local.php';
        $values = [];
        if (is_file($path)) {
            $resolved = realpath($path);
            if ($resolved === false || self::inside($resolved, dirname(__DIR__) . '/public')) {
                throw new ApiError('CONFIG_PUBLIC', 'Файл конфигурации не должен находиться в публичном каталоге.', 503);
            }
            $values = require $resolved;
            if (!is_array($values)) throw new ApiError('CONFIG_INVALID', 'Конфигурация должна возвращать массив.', 503);
        }
        foreach (['MISTRAL_API_KEY' => 'mistral_api_key','CUSTOMS_RUNTIME_DIR' => 'runtime_dir'] as $env => $key) {
            $value = getenv($env);
            if ($value !== false && $value !== '') $values[$key] = $value;
        }
        return new self($values);
    }

    public function get(string $key): mixed { return $this->values[$key] ?? null; }

    /** Mapping completion timeout; the mapping job lease is derived from it, never the other way round. */
    public function fieldMappingTimeout(): int
    {
        return $this->values['field_mapping_timeout'];
    }

    /** Lease for a claimed job: a mapping job always outlives its completion timeout, whatever job_lease_seconds says. */
    public function jobLeaseSeconds(string $kind): int
    {
        $lease = $this->values['job_lease_seconds'];
        return $kind === 'mapping' ? max($lease, $this->values['field_mapping_timeout'] + 60) : $lease;
    }

    /** Login settings: administrator, allowed EDS users, EDS verifier and attempt limits. */
    public function auth(): array { return $this->values['auth']; }

    private static function authSettings(mixed $auth): array
    {
        if (!is_array($auth)) throw new ApiError('CONFIG_INVALID', 'Секция auth должна быть массивом.', 503);
        $defaults = [
            'admin' => null,
            'allowed_users_file' => dirname(__DIR__) . '/config/allowed_users.txt',
            'eds' => [
                'enabled' => false,
                'environment' => 'production',
                'php_binary' => PHP_BINARY,
                'php_extension_dir' => null,
                'library_dir' => null,
                'library' => 'libkalkancryptwr-64.so.2.0.12',
                'timeout' => 15,
            ],
            'throttle' => ['max_failures' => 5, 'window' => 900, 'lock' => 900],
        ];
        foreach (['eds', 'throttle'] as $group) {
            if (isset($auth[$group]) && !is_array($auth[$group])) throw new ApiError('CONFIG_INVALID', 'Секция auth.' . $group . ' должна быть массивом.', 503);
        }
        $settings = $defaults;
        if (array_key_exists('admin', $auth)) $settings['admin'] = $auth['admin'];
        if (array_key_exists('allowed_users_file', $auth)) $settings['allowed_users_file'] = $auth['allowed_users_file'];
        $settings['eds'] = array_replace($defaults['eds'], $auth['eds'] ?? []);
        $settings['throttle'] = array_replace($defaults['throttle'], $auth['throttle'] ?? []);

        $admin = $settings['admin'];
        if ($admin !== null && (!is_array($admin) || !is_string($admin['login'] ?? null) || trim($admin['login']) === ''
            || !is_string($admin['password_hash'] ?? null) || password_get_info($admin['password_hash'])['algo'] === null)) {
            throw new ApiError('CONFIG_INVALID', 'auth.admin должен содержать login и password_hash (password_hash()).', 503);
        }
        if (!is_string($settings['allowed_users_file']) || $settings['allowed_users_file'] === '' || str_contains($settings['allowed_users_file'], "\0")) {
            throw new ApiError('CONFIG_INVALID', 'Неверный путь auth.allowed_users_file.', 503);
        }
        $eds = $settings['eds'];
        if (!is_bool($eds['enabled'])) throw new ApiError('CONFIG_INVALID', 'auth.eds.enabled должен быть true или false.', 503);
        if (!in_array($eds['environment'], ['production', 'test'], true)) throw new ApiError('CONFIG_INVALID', 'auth.eds.environment: production или test.', 503);
        foreach (['php_binary', 'php_extension_dir', 'library_dir', 'library'] as $key) {
            if ($eds[$key] !== null && (!is_string($eds[$key]) || $eds[$key] === '' || str_contains($eds[$key], "\0"))) {
                throw new ApiError('CONFIG_INVALID', 'Неверный параметр auth.eds.' . $key . '.', 503);
            }
        }
        if (!is_string($eds['library']) || !preg_match('/^[A-Za-z0-9._-]+$/D', $eds['library'])) throw new ApiError('CONFIG_INVALID', 'auth.eds.library — имя файла библиотеки.', 503);
        if (!is_int($eds['timeout']) || $eds['timeout'] < 1 || $eds['timeout'] > 120) throw new ApiError('CONFIG_INVALID', 'auth.eds.timeout — от 1 до 120 секунд.', 503);
        foreach (['max_failures', 'window', 'lock'] as $key) {
            if (!is_int($settings['throttle'][$key]) || $settings['throttle'][$key] < 1) throw new ApiError('CONFIG_INVALID', 'Неверный параметр auth.throttle.' . $key . '.', 503);
        }
        return $settings;
    }

    public function clientLimits(): array
    {
        return array_intersect_key($this->values, array_flip(['session_ttl','max_files','max_file_bytes','max_session_bytes','max_pages']));
    }

    public static function inside(string $path, string $root): bool
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (PHP_OS_FAMILY === 'Windows') { $path = strtolower($path); $root = strtolower($root); }
        return $path === $root || str_starts_with($path, $root . '/');
    }
}
