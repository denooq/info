<?php
declare(strict_types=1);

namespace Customs\Domain;

/**
 * Document priority of each graph (resources/registry/graph-priorities.v4.json): ordered levels of document codes.
 * Graphs of the user's field description rank every document code separately; other graphs keep one level per role.
 */
final class GraphPriorities
{
    private static ?array $data = null;

    public static function data(): array
    {
        return self::$data ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/graph-priorities.v4.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<array{rank: int, label: string, role: ?string, codes: list<string>}> */
    public static function levels(string $graphId): array
    {
        $levels = [];
        foreach (self::data()['graphs'][$graphId] ?? [] as $index => $level) $levels[] = ['rank' => $index + 1, 'label' => $level['label'], 'role' => $level['role'], 'codes' => $level['codes']];
        return $levels;
    }

    /** Rank of a document code in the graph priority; null when the code is outside it. */
    public static function rank(string $graphId, ?string $code): ?int
    {
        if ($code === null) return null;
        foreach (self::levels($graphId) as $level) if (in_array($code, $level['codes'], true)) return $level['rank'];
        return null;
    }
}
