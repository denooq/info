<?php
declare(strict_types=1);

use Customs\Domain\GraphPriorities;
use Customs\FieldMapping\FieldCatalog;

/** The previous registry (user field description), kept for the graphs that did not change and for comparison. */
function previousPriorities(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/graph-priorities.v3.json'), true, 512, JSON_THROW_ON_ERROR)['graphs'];
}

test('graph priorities follow the rows of the production cards; a code appears once per graph', function (): void {
    same('4.0.0', GraphPriorities::data()['version']);
    foreach (GraphPriorities::data()['graphs'] as $levels) {
        $codes = array_merge(...array_map(static fn(array $level): array => $level['codes'], $levels));
        same(count($codes), count(array_unique($codes)));
    }
});

test('graphs 14, 54, 44 and 23 keep the previous priority', function (): void {
    $previous = previousPriorities();
    foreach (['14', '54', '44', '23'] as $graphId) same($previous[$graphId], GraphPriorities::data()['graphs'][$graphId]);
});

test('key priorities of the production cards', function (): void {
    // Graph 2: every waybill of the route shares rank 1, the invoice is not a source.
    foreach (['02015', '02016', '02017', '02013', '02011', '02012'] as $code) same(1, GraphPriorities::rank('2', $code));
    same(2, GraphPriorities::rank('2', '03011'));
    same(null, GraphPriorities::rank('2', '04021'));
    truth(GraphPriorities::rank('9', '03011') < GraphPriorities::rank('9', '04021'), 'graph 9: contract before invoice');
    same(1, GraphPriorities::rank('24', '03011'));
    truth(GraphPriorities::rank('18', '02015') < GraphPriorities::rank('18', '09013'), 'graph 18: waybill before transit declaration');
    same(1, GraphPriorities::rank('29', '09013'));
    same(1, GraphPriorities::rank('30', '09026'));
    truth(GraphPriorities::rank('33', '05013') < GraphPriorities::rank('33', '04021'), 'graph 33: classification decision first');
    same(1, GraphPriorities::rank('34', '06015'));
    same(GraphPriorities::rank('35', '02015'), GraphPriorities::rank('35', '04131'));
    truth(GraphPriorities::rank('35', '04131') < GraphPriorities::rank('35', '04021'), 'graph 35: invoice last');
    same(1, GraphPriorities::rank('15a', '02015'));
    same(null, GraphPriorities::rank('22', '09013'));
});

test('field catalog targets carry the graph priority', function (): void {
    $consignor = array_values(array_filter((new FieldCatalog())->targets(), static fn(array $t): bool => $t['graphId'] === '2' && $t['field'] === 'party.name'))[0];
    same([['02015', '02017', '02013', '02016', '02014', '02011', '02012'], ['03011']], array_column($consignor['priority'], 'codes'));
});
