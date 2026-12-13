<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Domain\Draft;
use Customs\Domain\SourceRoles;

/**
 * Declaration fields the AI searches for, built from the graph registries:
 * graphs with fillMode extract|mixed; a field is a target when it is extracted from documents
 * or calculated in a graph whose priorities name document roles (e.g. graph 22 invoice total).
 * Graph 44 is excluded: its records are built per uploaded file from documentRecords.
 */
final class FieldCatalog
{
    private const ROOT = __DIR__ . '/../../resources/registry/';

    private ?array $graphs = null;

    /** @return list<array{graphId: string, graphTitle: string, field: string, key: string, fieldScope: string, label: string, type: string, scope: string, entityRole: ?string, fillMode: string, priority: list<array{rank: int, label: string, role: ?string, codes: list<string>}>}> */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->graphs() as $graph) {
            // Graph 44 is built from documentRecords; graph 16 is computed from the goods origin countries (graph 34).
            if (in_array($graph['id'], ['44', '16'], true) || !in_array($graph['fillMode'], ['extract', 'mixed'], true)) continue;
            $documentPriority = array_filter($graph['priority'], static fn(array $item): bool => $item['role'] !== null) !== [];
            foreach ($graph['fields'] as $field) {
                $acquisition = $field['acquisition'] ?? [];
                if (!in_array('extract', $acquisition, true) && !(in_array('calculated', $acquisition, true) && $documentPriority)) continue;
                $targets[] = [
                    'graphId' => $graph['id'],
                    'graphTitle' => $graph['title'],
                    'field' => $field['id'],
                    'key' => $field['key'],
                    'fieldScope' => $field['scope'],
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'scope' => $graph['scope'],
                    'entityRole' => $graph['entityRole'],
                    'fillMode' => $graph['fillMode'],
                    'priority' => $graph['priority'],
                ];
            }
        }
        return $targets;
    }

    /** Draft address of a target: parties and transports by graph entity role, goods by invoice line. */
    public static function address(array $target, ?int $line): array
    {
        $entityId = match ($target['fieldScope']) {
            'party' => 'party-' . $target['entityRole'],
            'transport' => 'transport-' . $target['entityRole'],
            'goods' => $line === null ? null : 'goods-' . $line,
            default => null,
        };
        return ['entityId' => $entityId, 'address' => Draft::address($target['fieldScope'], $entityId, $target['key'])];
    }

    /** Every graph with its title, fill mode and resolved document priority. */
    public function graphs(): array
    {
        if ($this->graphs !== null) return $this->graphs;
        $bindings = self::json('graph-bindings.v2.json')['graphs'];
        $sources = [];
        foreach (self::json('graphs.sources.v2.json')['graphs'] as $graph) $sources[$graph['id']] = $graph;
        $fields = [];
        foreach (self::json('fields.v1.json')['fields'] as $field) $fields[$field['id']] = $field;
        $roles = SourceRoles::data()['roles'];
        $this->graphs = [];
        foreach ($bindings as $binding) {
            $priority = [];
            foreach ($sources[$binding['id']]['priorities'] ?? [] as $index => $label) {
                if (!is_string($label) || trim($label) === '') continue;
                $role = null; $codes = [];
                foreach ($roles as $name => $item) {
                    if (mb_strtolower(trim($label)) === $item['sourceLabel']) { $role = $name; $codes = $item['codes']; }
                }
                $priority[] = ['rank' => $index + 1, 'label' => trim($label), 'role' => $role, 'codes' => $codes];
            }
            $this->graphs[] = [
                'id' => $binding['id'],
                'title' => $sources[$binding['id']]['title'] ?? $binding['id'],
                'scope' => $binding['scope'],
                'fillMode' => $binding['fillMode'],
                'entityRole' => $binding['entityRole'] ?? null,
                'priority' => $priority,
                'fields' => array_values(array_filter(array_map(static fn(string $id): ?array => $fields[$id] ?? null, $binding['fieldBindings']))),
            ];
        }
        return $this->graphs;
    }

    private static function json(string $file): array
    {
        return json_decode((string) file_get_contents(self::ROOT . $file), true, 512, JSON_THROW_ON_ERROR);
    }
}
