<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

/**
 * Compares a mapping.json result with a hand-made expected.json of a reference corpus.
 * Every expectation yields one row: match, mismatch or missing.
 */
final class MappingComparison
{
    public function compare(array $mapping, array $expected): array
    {
        $rows = [];
        foreach ($expected['goodsLines'] ?? [] as $line) $rows[] = $this->compareGoodsLine($mapping, $line);
        foreach ($expected['fields'] ?? [] as $field) $rows[] = $this->compareField($mapping, $field);
        foreach ($expected['forbidden'] ?? [] as $forbidden) $rows[] = $this->compareForbidden($mapping, $forbidden);
        foreach ($expected['documentRecords'] ?? [] as $record) array_push($rows, ...$this->compareRecord($mapping, $record));
        $summary = ['match' => 0, 'mismatch' => 0, 'missing' => 0];
        foreach ($rows as $row) $summary[$row['result']]++;
        return ['summary' => $summary, 'rows' => $rows];
    }

    /**
     * Compares a new mapping.json with a baseline of the same documents: found fields, changed selections
     * (required fields marked), graph 44 records, goods lines and rejected candidates by reason.
     *
     * @param list<string> $required field ids that are always required
     */
    public function diff(array $old, array $new, array $required = []): array
    {
        $oldFields = self::selections($old);
        $newFields = self::selections($new);
        $rows = [];
        foreach (array_unique([...array_keys($oldFields), ...array_keys($newFields)]) as $key) {
            $before = $oldFields[$key] ?? null;
            $after = $newFields[$key] ?? null;
            if ($before !== null && $after !== null && self::normalize($before) === self::normalize($after)) continue;
            $result = $before === null ? 'gained' : ($after === null ? 'lost' : 'changed');
            $field = explode('|', $key)[1];
            $rows[] = ['key' => $key, 'result' => $result, 'required' => in_array($field, $required, true), 'before' => $before, 'after' => $after];
        }
        foreach (self::records($old) as $key => $before) {
            $after = self::records($new)[$key] ?? null;
            if ($after === $before) continue;
            $rows[] = ['key' => $key, 'result' => $after === null ? 'lost' : 'changed', 'required' => true, 'before' => $before, 'after' => $after];
        }
        $summary = [
            'foundBefore' => count($oldFields), 'foundAfter' => count($newFields),
            'goodsBefore' => count(array_filter($old['goods'] ?? [], static fn(array $g): bool => ($g['status'] ?? null) === 'found')),
            'goodsAfter' => count(array_filter($new['goods'] ?? [], static fn(array $g): bool => ($g['status'] ?? null) === 'found')),
            'rejectedBefore' => self::rejected($old), 'rejectedAfter' => self::rejected($new),
            'completionTokensBefore' => $old['usage']['completion_tokens'] ?? null, 'completionTokensAfter' => $new['usage']['completion_tokens'] ?? null,
            'lost' => 0, 'changed' => 0, 'gained' => 0, 'requiredRegressions' => 0,
        ];
        foreach ($rows as $row) {
            $summary[$row['result']]++;
            if ($row['required'] && $row['result'] !== 'gained') $summary['requiredRegressions']++;
        }
        return ['summary' => $summary, 'rows' => $rows];
    }

    public function formatDiff(array $diff): string
    {
        $lines = [];
        foreach ($diff['rows'] as $row) $lines[] = sprintf('%-8s %s%-45s before=%s after=%s', strtoupper($row['result']), $row['required'] ? '*' : ' ', $row['key'], $row['before'] ?? '-', $row['after'] ?? '-');
        $s = $diff['summary'];
        $lines[] = sprintf('found %d -> %d; goods %d -> %d; lost=%d changed=%d gained=%d required regressions=%d; completion tokens %s -> %s',
            $s['foundBefore'], $s['foundAfter'], $s['goodsBefore'], $s['goodsAfter'], $s['lost'], $s['changed'], $s['gained'], $s['requiredRegressions'], $s['completionTokensBefore'] ?? '?', $s['completionTokensAfter'] ?? '?');
        $lines[] = 'rejected before ' . json_encode($s['rejectedBefore']) . ' after ' . json_encode($s['rejectedAfter']);
        return implode("\n", $lines) . "\n";
    }

    /** @return array<string, string> "graph|field|line" => selected value */
    private static function selections(array $mapping): array
    {
        $result = [];
        foreach ($mapping['fields'] ?? [] as $field) {
            $selected = $field['selected'] ?? null;
            if (!is_array($selected) || ($field['field'] ?? null) === null) continue;
            $result[$field['graphId'] . '|' . $field['field'] . '|' . ($field['line'] ?? '')] = (string) ($selected['normalized'] ?? $selected['value'] ?? '');
        }
        return $result;
    }

    /** @return array<string, string> "44|code|part" => found value or "default" */
    private static function records(array $mapping): array
    {
        $result = [];
        foreach ($mapping['documentRecords'] ?? [] as $record) foreach (['number', 'date'] as $part) {
            $item = $record[$part] ?? [];
            $result['44|' . ($record['code'] ?? '?') . '|' . $part . '|' . ($record['fileName'] ?? '')] = ($item['status'] ?? null) === 'found' ? (string) $item['value'] : 'default';
        }
        return $result;
    }

    /** @return array<string, int> reject reason => count over all candidates */
    private static function rejected(array $mapping): array
    {
        $result = [];
        foreach ($mapping['fields'] ?? [] as $field) foreach ($field['candidates'] ?? [] as $candidate) {
            if (($candidate['verified'] ?? true) !== false) continue;
            $reason = (string) ($candidate['rejectReason'] ?? 'unknown');
            $result[$reason] = ($result[$reason] ?? 0) + 1;
        }
        ksort($result);
        return $result;
    }

    public function format(array $comparison): string
    {
        $lines = [];
        foreach ($comparison['rows'] as $row) {
            $lines[] = sprintf('%-8s %-45s expected=%s actual=%s%s', strtoupper($row['result']), $row['key'], $row['expected'], $row['actual'], $row['note'] === '' ? '' : '  (' . $row['note'] . ')');
        }
        $summary = $comparison['summary'];
        $lines[] = sprintf('match=%d mismatch=%d missing=%d', $summary['match'], $summary['mismatch'], $summary['missing']);
        return implode("\n", $lines) . "\n";
    }

    private function compareGoodsLine(array $mapping, array $line): array
    {
        $key = 'goods line ' . $line['line'];
        foreach ($mapping['goods'] ?? [] as $goods) {
            if (($goods['line'] ?? null) !== $line['line']) continue;
            $actual = (string) ($goods['description'] ?? '');
            $ok = str_contains(self::normalize($actual), self::normalize($line['contains']));
            return self::row($key, $line['contains'], $actual, $ok ? 'match' : 'mismatch');
        }
        return self::row($key, $line['contains'], '-', 'missing');
    }

    private function compareField(array $mapping, array $expected): array
    {
        $key = sprintf('graph %s %s%s', $expected['graphId'], $expected['field'], $expected['line'] === null ? '' : ' line ' . $expected['line']);
        $field = $this->findField($mapping, $expected['graphId'], $expected['field'], $expected['line']);
        $selected = $field['selected'] ?? null;
        if ($field === null || !is_array($selected)) {
            return self::row($key, (string) $expected['value'], $field === null ? '-' : 'status ' . ($field['status'] ?? '?'), 'missing');
        }
        $actual = (string) ($selected['normalized'] ?? $selected['value'] ?? '');
        $notes = [];
        $ok = self::valuesMatch((string) $expected['value'], $actual, $expected['match'] ?? 'equals');
        if (isset($expected['status']) && ($field['status'] ?? null) !== $expected['status']) {
            $ok = false;
            $notes[] = 'status ' . ($field['status'] ?? '?') . ' != ' . $expected['status'];
        }
        if (($expected['documentCode'] ?? null) !== null && !in_array($selected['documentCode'] ?? null, explode('|', $expected['documentCode']), true)) {
            $ok = false;
            $notes[] = 'document ' . ($selected['documentCode'] ?? '?') . ' != ' . $expected['documentCode'];
        }
        return self::row($key, (string) $expected['value'], $actual, $ok ? 'match' : 'mismatch', implode('; ', $notes));
    }

    private function compareForbidden(array $mapping, array $forbidden): array
    {
        $key = sprintf('graph %s %s not from %s', $forbidden['graphId'], $forbidden['field'], $forbidden['documentCode']);
        $field = $this->findField($mapping, $forbidden['graphId'], $forbidden['field'], $forbidden['line']);
        $actual = $field['selected']['documentCode'] ?? '-';
        return self::row($key, 'not ' . $forbidden['documentCode'], (string) $actual, $actual === $forbidden['documentCode'] ? 'mismatch' : 'match', $forbidden['reason'] ?? '');
    }

    private function compareRecord(array $mapping, array $expected): array
    {
        $record = null;
        foreach ($mapping['documentRecords'] ?? [] as $candidate) if (($candidate['code'] ?? null) === $expected['code']) { $record = $candidate; break; }
        $rows = [];
        foreach (['number', 'date'] as $part) {
            $key = sprintf('graph 44 %s %s', $expected['code'], $part);
            $allowed = implode('|', $expected[$part]);
            if ($record === null) { $rows[] = self::row($key, $allowed, '-', 'missing'); continue; }
            $value = (string) ($record[$part]['value'] ?? '');
            $status = (string) ($record[$part]['status'] ?? '');
            $actual = $status === 'default' ? 'default(' . $value . ')' : $value;
            $ok = false;
            foreach ($expected[$part] as $option) {
                if ($option === '*' || ($option === 'default' && $status === 'default') || ($status !== 'default' && self::normalize($option) === self::normalize($value))) $ok = true;
            }
            $rows[] = self::row($key, $allowed, $actual, $ok ? 'match' : 'mismatch');
        }
        return $rows;
    }

    private function findField(array $mapping, string $graphId, string $fieldId, ?int $line): ?array
    {
        foreach ($mapping['fields'] ?? [] as $field) {
            if (($field['graphId'] ?? null) === $graphId && ($field['field'] ?? null) === $fieldId && ($field['line'] ?? null) === $line) return $field;
        }
        return null;
    }

    private static function valuesMatch(string $expected, string $actual, string $mode): bool
    {
        return match ($mode) {
            'number' => is_numeric(self::number($expected)) && is_numeric(self::number($actual)) && (float) self::number($expected) === (float) self::number($actual),
            'contains' => str_contains(self::normalize($actual), self::normalize($expected)),
            default => self::normalize($expected) === self::normalize($actual),
        };
    }

    private static function number(string $value): string
    {
        return str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($value));
    }

    private static function normalize(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($value)) ?? '');
    }

    private static function row(string $key, string $expected, string $actual, string $result, string $note = ''): array
    {
        return compact('key', 'expected', 'actual', 'result', 'note');
    }
}
