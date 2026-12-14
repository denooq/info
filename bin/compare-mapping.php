<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';

// Usage: php bin/compare-mapping.php <mapping.json> <expected.json>
//        php bin/compare-mapping.php --baseline <old mapping.json> <new mapping.json>
// Exit code 0 when every expectation matches (or nothing was lost against the baseline), 1 otherwise.
$read = static fn(string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$comparison = new Customs\FieldMapping\MappingComparison();
if (($argv[1] ?? null) === '--baseline') {
    [, , $oldPath, $newPath] = $argv + [null, null, null, null];
    if ($oldPath === null || $newPath === null) { fwrite(STDERR, "Usage: php bin/compare-mapping.php --baseline <old> <new>\n"); exit(2); }
    $required = [];
    foreach ($read(dirname(__DIR__) . '/resources/registry/fields.v1.json')['fields'] as $field) if (($field['requiredWhen'] ?? null) === true) $required[] = $field['id'];
    $diff = $comparison->diff($read($oldPath), $read($newPath), $required);
    echo $comparison->formatDiff($diff);
    exit($diff['summary']['lost'] + $diff['summary']['requiredRegressions'] === 0 ? 0 : 1);
}
[$script, $mappingPath, $expectedPath] = $argv + [null, null, null];
if ($mappingPath === null || $expectedPath === null) {
    fwrite(STDERR, "Usage: php bin/compare-mapping.php <mapping.json> <expected.json>\n");
    exit(2);
}
$result = $comparison->compare($read($mappingPath), $read($expectedPath));
echo $comparison->format($result);
exit($result['summary']['mismatch'] + $result['summary']['missing'] === 0 ? 0 : 1);
