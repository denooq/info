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
    'field_mapping_context_bytes' => 400000, // Larger requests are split by graph groups.
    'field_mapping_timeout' => 300, // Seconds for one mapping completion.
    'http_timeout' => 120,
    'job_lease_seconds' => 360, // Must exceed http_timeout; mapping jobs get at least field_mapping_timeout + 60 s.
    'job_attempts' => 3,
    'secure_cookie' => true, // false only for local HTTP development.
];
