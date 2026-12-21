<?php
declare(strict_types=1);

// Copy to local.php outside the public directory. Never commit the real key.
return [
    'mistral_api_key' => '', // Or set MISTRAL_API_KEY on the backend.
    'runtime_dir' => sys_get_temp_dir() . '/customs-mvp',
    'session_ttl' => 7200, // Idle timeout; successful user actions renew it, polling and workers do not.
    'max_files' => 20,
    'max_file_bytes' => 10 * 1024 * 1024,
    'max_session_bytes' => 50 * 1024 * 1024,
    'max_pages' => 100,
    'max_unpacked_bytes' => 64 * 1024 * 1024,
    'max_runtime_bytes' => 256 * 1024 * 1024,
    'ocr_model' => 'mistral-ocr-4-1',
    'ocr_provider' => 'mistral',
    'mapping_provider' => 'mistral',
    'field_mapping_model' => 'mistral-large-latest', // Model that maps document text to declaration fields.
    'tnved_model' => 'mistral-medium-latest', // Fast model that picks the graph 33 code by the goods name.
    'field_mapping_context_bytes' => 400000, // Larger requests are split by graph groups.
    'field_mapping_timeout' => 300, // Seconds for one mapping completion.
    'http_timeout' => 120,
    'job_lease_seconds' => 360, // Must exceed http_timeout; mapping jobs get at least field_mapping_timeout + 60 s.
    'job_attempts' => 3,
    'secure_cookie' => true, // false only for local HTTP development.
    'auth' => [
        // Example administrator admin / admin. This hash is accepted only from 127.0.0.1 / ::1;
        // on a server set your own: php -r "echo password_hash('...', PASSWORD_DEFAULT), PHP_EOL;"
        'admin' => ['login' => 'admin', 'password_hash' => '$2y$10$VZJN6Qnc.xXJXAMB7KDTpeMTsw5/qbE8lfvM2IrJ1F2bYF8d98xxa'],
        // Lines "BIN;IIN" (12 digits each). No file means nobody can log in with EDS.
        'allowed_users_file' => __DIR__ . '/allowed_users.txt',
        'eds' => [
            'enabled' => false, // true once the KalkanCrypt libraries are uploaded (docs/auth.md).
            'environment' => 'production', // production | test: which NUC root certificates are trusted.
            'php_binary' => '/opt/alt/php83/usr/bin/php',
            'php_extension_dir' => '/opt/alt/php83/usr/lib64/php/modules',
            'library_dir' => '/var/www/vhosts/example.kz/private/kalkan',
            'library' => 'libkalkancryptwr-64.so.2.0.12',
            'timeout' => 15,
        ],
        'throttle' => ['max_failures' => 5, 'window' => 900, 'lock' => 900],
    ],
];
