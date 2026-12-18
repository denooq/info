<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

/**
 * Deterministic choice among verified candidates by the graph's document priority (graph-priorities.v4.json).
 * Candidates from documents outside the priority are chosen only when no priority document gave a value.
 */
final class PrioritySelector
{
    /**
     * @param array $target FieldCatalog target (priority with role codes)
     * @param list<array> $candidates each with verified, documentCode, value, normalized, quote
     * @param list<string> $presentCodes document codes recognized in this session
     * @return array{priority: list<array>, candidates: list<array>, selected: ?array, status: string, reason: ?string}
     */
    public function select(array $target, array $candidates, array $presentCodes): array
    {
        $priority = array_map(static fn(array $item): array => [...$item, 'present' => array_intersect($item['codes'], $presentCodes) !== []], $target['priority']);
        foreach ($candidates as $index => $candidate) {
            $candidates[$index]['rank'] = self::rank($priority, $candidate['documentCode'] ?? null);
            $candidates[$index]['order'] = $index;
        }
        usort($candidates, static function (array $a, array $b): int {
            return [(int) !$a['verified'], $a['rank'] ?? PHP_INT_MAX, (int) !empty($a['deferred']), -mb_strlen($a['quote'] ?? ''), $a['order']]
                <=> [(int) !$b['verified'], $b['rank'] ?? PHP_INT_MAX, (int) !empty($b['deferred']), -mb_strlen($b['quote'] ?? ''), $b['order']];
        });
        $candidates = array_map(static function (array $candidate): array { unset($candidate['order'], $candidate['deferred']); return $candidate; }, $candidates);
        $verified = array_values(array_filter($candidates, static fn(array $candidate): bool => $candidate['verified']));
        // Trailers are listed next to the tractor, never chosen instead of it or counted as a different value.
        $vehicles = array_values(array_filter($verified, static fn(array $candidate): bool => empty($candidate['trailer'])));
        if ($vehicles !== []) $verified = $vehicles;
        if ($verified === []) {
            return ['priority' => $priority, 'candidates' => $candidates, 'selected' => null, 'status' => 'not_found', 'reason' => $candidates === [] ? 'no_candidates' : 'all_rejected'];
        }
        $best = $verified[0];
        $selectedIndex = array_search($best, $candidates, true);
        $reason = self::reason($priority, $best);
        $conflict = false;
        foreach ($verified as $other) {
            if ($other === $best || $other['rank'] === null) continue;
            if (!self::equivalent($best, $other, $target['type'])) $conflict = true;
        }
        return [
            'priority' => $priority,
            'candidates' => $candidates,
            'selected' => ['candidate' => $selectedIndex, ...array_intersect_key($best, array_flip(['value', 'normalized', 'documentCode', 'fileName', 'page', 'quote', 'rank'])), 'reason' => $reason],
            'status' => $conflict ? 'conflict' : 'found',
            'reason' => $conflict ? 'different_values_in_priority_documents' : null,
        ];
    }

    public static function rank(array $priority, ?string $documentCode): ?int
    {
        if ($documentCode === null) return null;
        foreach ($priority as $item) if (in_array($documentCode, $item['codes'], true)) return $item['rank'];
        return null;
    }

    /** Same fact written differently: equal numbers, equal canonical text, or one name contained in the other. */
    public static function equivalent(array $a, array $b, string $type): bool
    {
        $left = (string) ($a['normalized'] ?? $a['value']);
        $right = (string) ($b['normalized'] ?? $b['value']);
        if (in_array($type, ['decimal', 'integer'], true)) {
            $x = QuoteVerifier::number($left);
            $y = QuoteVerifier::number($right);
            if ($x !== null && $y !== null) return abs($x - $y) < 0.000001;
        }
        $canonical = static fn(string $text): string => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)) ?? '';
        $l = $canonical($left);
        $r = $canonical($right);
        if ($l === $r) return true;
        return min(mb_strlen($l), mb_strlen($r)) >= 4 && (str_contains($l, $r) || str_contains($r, $l));
    }

    private static function reason(array $priority, array $candidate): string
    {
        if ($candidate['rank'] === null) return 'outside priority (' . ($candidate['documentCode'] ?? '?') . ')';
        foreach ($priority as $item) if ($item['rank'] === $candidate['rank']) return 'priority ' . $item['rank'] . ' (' . ($item['role'] ?? $item['label']) . ')';
        return 'priority ' . $candidate['rank'];
    }
}
