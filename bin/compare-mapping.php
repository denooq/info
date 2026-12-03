<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';

// Usage: php bin/compare-mapping.php <mapping.json> <expected.json>
// Exit code 0 when every expectation matches, 1 otherwise.
[$script, $mappingPath, $expectedPath] = $argv + [null, null, null];
if ($mappingPath === null || $expectedPath === null) {
    fwrite(STDERR, "Usage: php bin/compare-mapping.php <mapping.json> <expected.json>\n");
    exit(2);
}
$read = static fn(string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$comparison = (new Customs\FieldMapping\MappingComparison())->compare($read($mappingPath), $read($expectedPath));
echo (new Customs\FieldMapping\MappingComparison())->format($comparison);
exit($comparison['summary']['mismatch'] + $comparison['summary']['missing'] === 0 ? 0 : 1);
