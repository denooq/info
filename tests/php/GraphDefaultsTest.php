<?php
declare(strict_types=1);

use Customs\Domain\Draft;
use Customs\Domain\GraphDefaults;
use Customs\Domain\Registry;

function defaultsDraft(array $kinds = []): array
{
    $model = new Draft(new Registry());
    $draft = $model->empty();
    foreach ($kinds as $i => $kind) $draft['documents'][] = ['id' => 'doc-' . $i, ...$model->row('document'), 'kind' => $kind];
    return $draft;
}

function transportMode(array $draft, string $stage): mixed
{
    foreach ($draft['transports'] as $row) if ($row['stage'] === $stage) return $row['mode'];
    return 'missing';
}

test('graph 24, 37 and the intellectual property sign get profile defaults on an empty draft; graph 39 waits for the quota question', function (): void {
    $draft = GraphDefaults::apply(defaultsDraft());
    same(['021', '00'], [$draft['declaration']['transactionCode'], $draft['declaration']['transactionFeature']]);
    same('profile', $draft['fieldStates']['declaration/_/transactionCode']['status']);
    $goods = $draft['goods'][0];
    same(['00', '000', 'N'], [$goods['previousProcedure'], $goods['movementFeature'], $goods['intellectualPropertyCode']]);
    // Graph 39 has no default: «Нужна квота на этот товар?» is asked on the «Опросник» tab (DT-Facts, section 7).
    same(null, $goods['hasQuota']);
});

test('defaults never overwrite a user value; an emptied default comes back', function (): void {
    $draft = defaultsDraft();
    $draft['declaration']['transactionCode'] = '021';
    $draft['fieldStates']['declaration/_/transactionCode'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
    $draft = GraphDefaults::apply($draft);
    same('021', $draft['declaration']['transactionCode']);
    same('manual', $draft['fieldStates']['declaration/_/transactionCode']['status']);
    $draft['declaration']['transactionFeature'] = null;
    same('00', GraphDefaults::apply($draft)['declaration']['transactionFeature']);
});

test('transport mode follows the transport document kind', function (): void {
    $road = GraphDefaults::apply(defaultsDraft(['04021', '02016']));
    same(['31', '31'], [transportMode($road, 'border'), transportMode($road, 'arrival')]);
    same(['rule', 'transport_document'], [$road['fieldStates']['transport/transport-border/mode']['status'], $road['fieldStates']['transport/transport-border/mode']['rule']]);
    same(false, $road['declaration']['container']);
    $air = GraphDefaults::apply(defaultsDraft(['02017']));
    same('40', transportMode($air, 'border'));
    same(false, $air['declaration']['container']); // graph 19 is 0 without containers, whatever the transport
    $none = GraphDefaults::apply(defaultsDraft(['04021']));
    same('31', transportMode($none, 'border'));
    same('profile', $none['fieldStates']['transport/transport-border/mode']['status']);
    $sea = GraphDefaults::apply(defaultsDraft(['02011']));
    same(null, transportMode($sea, 'border'));
});

test('a manual transport mode stays and a rule-owned mode follows removed documents', function (): void {
    $draft = defaultsDraft(['02016']);
    foreach ($draft['transports'] as &$row) if ($row['stage'] === 'border') $row['mode'] = '40';
    unset($row);
    $draft['fieldStates']['transport/transport-border/mode'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
    $draft = GraphDefaults::apply($draft);
    same(['40', '31'], [transportMode($draft, 'border'), transportMode($draft, 'arrival')]);
    $draft['documents'][0]['kind'] = '02011';
    $draft = GraphDefaults::apply($draft);
    same([null, '40'], [transportMode($draft, 'arrival'), transportMode($draft, 'border')]);
    same(false, $draft['declaration']['container']);
});

test('graph texts made only of defaults are labelled by origin in the projection', function (): void {
    $state = ['draft' => defaultsDraft(['02016']), 'dataRevision' => 1, 'calculation' => null, 'candidates' => [], 'evidence' => []];
    $compact = new Customs\Domain\CompactGraphs();
    $graph24 = $compact->item($state, '24', null);
    same(['021 00', 'auto', 'profile'], [$graph24['value'], $graph24['status'], $graph24['origin']]);
    $state['draft'] = GraphDefaults::apply($state['draft']);
    same('transport_document', $state['draft']['fieldStates']['transport/transport-border/mode']['rule']);
});

test('graphs 18/21 for air transport keep only the flight number, without the carrier code', function (): void {
    same('8028', \Customs\Domain\GraphDefaults::flightNumber('LH 8028'));
    same('8217', \Customs\Domain\GraphDefaults::flightNumber('G18217'));
    same('851;8028', \Customs\Domain\GraphDefaults::flightNumber('KC-851; lh8028'));
    same('8217', \Customs\Domain\GraphDefaults::flightNumber('8217'));
    same('ABC123', \Customs\Domain\GraphDefaults::flightNumber('ABC123'));
});
