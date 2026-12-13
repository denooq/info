<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\DeclarationDate;
use Customs\Domain\GraphDefaults;

function airDraft(): array
{
    $s = completeDraftState();
    foreach ($s['draft']['transports'] as &$row) {
        $row['mode'] = '40'; $row['registration'] = null; $row['country'] = null;
        $s['draft']['fieldStates']['transport/'.$row['id'].'/mode'] = DeclarationDate::meta('manual');
        foreach (['registration', 'country'] as $key) $s['draft']['fieldStates']['transport/'.$row['id'].'/'.$key] = DeclarationDate::meta('unknown');
    }
    unset($row);
    unset($s['draft']['graphTexts']['graph/18/_'], $s['draft']['graphTexts']['graph/21/_']);
    return $s;
}

test('an air waybill flight read only for graph 21 fills graph 18; the country is optional for air', function (): void {
    $s = airDraft();
    foreach ($s['draft']['transports'] as &$row) if ($row['stage'] === 'border') $row['registration'] = '8217';
    unset($row);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    $arrival = array_column($s['draft']['transports'], null, 'stage')['arrival'];
    same('8217', $arrival['registration']);
    same('linked', $s['draft']['fieldStates']['transport/'.$arrival['id'].'/registration']['status']);
    same(true, $s['draft']['fieldStates']['transport/'.$arrival['id'].'/registration']['needsReview']);
    $graphs = [];
    foreach ((new Customs\Domain\CompactGraphs())->project($s) as $item) if ($item['entityId'] === null) $graphs[$item['graphId']] = $item;
    truth($graphs['18']['status'] !== 'missing', json_encode($graphs['18'], JSON_UNESCAPED_UNICODE));
    truth($graphs['21']['status'] !== 'missing', json_encode($graphs['21'], JSON_UNESCAPED_UNICODE));
    $errors = array_filter((new Customs\Domain\ReviewValidator())->validate($s)['errors'], fn($e) => in_array($e['graphId'], ['18', '21'], true) && ($e['severity'] ?? '') === 'blocking');
    same([], array_values($errors));
});

test('the copy follows graph 21 and stops at a user edit of graph 18', function (): void {
    $s = airDraft();
    foreach ($s['draft']['transports'] as &$row) if ($row['stage'] === 'border') $row['registration'] = '8217';
    unset($row);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    foreach ($s['draft']['transports'] as &$row) if ($row['stage'] === 'border') $row['registration'] = 'KC908';
    unset($row);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same('KC908', array_column($s['draft']['transports'], null, 'stage')['arrival']['registration']);
    $s = (new Customs\Domain\GraphEdits())->edit($s, '18', null, 'KC999');
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same('KC999', array_column($s['draft']['transports'], null, 'stage')['arrival']['registration']);
});
