<?php
declare(strict_types=1);

use Customs\Domain\GraphPriorities;
use Customs\Domain\SourceRoles;
use Customs\FieldMapping\FieldCatalog;

/** Document codes of each graph section in the user's field description, in the order written. */
function describedPriorities(): array
{
    $text = (string) file_get_contents(dirname(__DIR__, 2) . '/reference/source-documents/ДТ40/описание полей.txt');
    $result = [];
    foreach (preg_split('/^-{10,}\s*$/mu', $text) as $section) {
        if (!preg_match('/^\s*Граф[аы]\s+([0-9]+)(?:а)?(?:\s+и\s+([0-9]+а))?/u', $section, $heading)) continue;
        $ids = [$heading[1]];
        if (($heading[2] ?? '') !== '') $ids[] = str_replace('а', 'a', $heading[2]);
        $start = mb_strpos($section, 'Приоритет источников');
        if ($start === false) continue;
        $priority = mb_substr($section, $start);
        $end = mb_strpos($priority, 'Бизнес-логика');
        if ($end !== false) $priority = mb_substr($priority, 0, $end);
        preg_match_all('/\b([0-9]{5})\b/u', $priority, $codes);
        $codes = array_values(array_unique($codes[1]));
        if ($codes === []) continue;
        foreach ($ids as $id) $result[$id] = $codes;
    }
    return $result;
}

test('graph priorities follow the user field description code by code', function (): void {
    $described = describedPriorities();
    foreach (['6', '11', '15', '15a', '16', '17', '17a', '18', '19', '20', '21', '22', '25', '26', '29', '30', '31', '33', '34', '35', '36', '38', '39', '41', '42', '43', '54'] as $graphId) {
        truth(isset($described[$graphId]), 'described ' . $graphId);
        $levels = GraphPriorities::levels($graphId);
        same($described[$graphId], array_merge(...array_column($levels, 'codes')));
        foreach ($levels as $level) same(1, count($level['codes']));
    }
    foreach (GraphPriorities::data()['described'] as $graphId) truth(isset($described[$graphId]), 'registry marks ' . $graphId . ' as described');
});

test('graphs outside the description keep their role priority, so the parties page selects as before', function (): void {
    $sources = [];
    foreach (json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/graphs.sources.v2.json'), true)['graphs'] as $graph) $sources[$graph['id']] = $graph;
    $roles = SourceRoles::data()['roles'];
    foreach (['2', '8', '9', '14'] as $graphId) {
        $levels = GraphPriorities::levels($graphId);
        same(array_values(array_filter(array_map('trim', $sources[$graphId]['priorities']))), array_column($levels, 'label'));
        same(['transport', 'invoice', 'contract'], array_values(array_intersect(['transport', 'invoice', 'contract'], array_column($levels, 'role'))));
        foreach ($levels as $level) same($roles[$level['role']]['codes'], $level['codes']);
        // All transport documents share one rank, as before.
        same(GraphPriorities::rank($graphId, '02015'), GraphPriorities::rank($graphId, '02017'));
    }
    $consignor = array_values(array_filter((new FieldCatalog())->targets(), static fn(array $t): bool => $t['graphId'] === '2' && $t['field'] === 'party.name'))[0];
    same(['transport', 'invoice', 'contract'], array_column($consignor['priority'], 'role'));
});

test('key priorities of the description', function (): void {
    same(1, GraphPriorities::rank('35', '02015'));
    truth(GraphPriorities::rank('35', '02015') < GraphPriorities::rank('35', '02017'), 'CMR before AWB');
    truth(GraphPriorities::rank('35', '02017') < GraphPriorities::rank('35', '04131'), 'waybill before packing list');
    truth(GraphPriorities::rank('20', '03012') < GraphPriorities::rank('20', '03011') && GraphPriorities::rank('20', '03011') < GraphPriorities::rank('20', '04021'), 'graph 20: supplement, contract, invoice');
    truth(GraphPriorities::rank('22', '03011') < GraphPriorities::rank('22', '04021'), 'graph 22: contract before invoice');
    same(1, GraphPriorities::rank('18', '09013'));
    same(1, GraphPriorities::rank('30', '09026'));
    same(1, GraphPriorities::rank('15a', '02015'));
    same(null, GraphPriorities::rank('22', '09013'));
});
