<?php
declare(strict_types=1);

use Customs\Documents\Intake;

function intakeState(): array
{
    return [
        'documents' => [
            'f1' => ['id' => 'f1', 'name' => 'Комплект.pdf', 'pages' => 12],
            'f2' => ['id' => 'f2', 'name' => 'Инвойс.pdf', 'pages' => 2],
        ],
        'draft' => ['documents' => [], 'fieldStates' => []],
    ];
}

test('block id is stable for the same file and page range', function (): void {
    same(Intake::blockId('f1', 2, 7), Intake::blockId('f1', 2, 7));
    truth(Intake::blockId('f1', 2, 7) !== Intake::blockId('f1', 2, 8));
    truth(Intake::blockId('f1', 2, 7) !== Intake::blockId('f2', 2, 7));
});

test('a bundle split keeps classified documents active and ignores unknown kinds and uncovered pages', function (): void {
    $state = Intake::withClassification(intakeState(), 'f1', [
        ['fromPage' => 2, 'toPage' => 7, 'code' => '04021'],
        ['fromPage' => 1, 'toPage' => 1, 'code' => '03011'],
        ['fromPage' => 8, 'toPage' => 8, 'code' => null],
    ]);
    $active = Intake::activeBlocks($state);
    same([[1, 1, '03011'], [2, 7, '04021']], array_map(static fn(array $b): array => [$b['fromPage'], $b['toPage'], $b['code']], $active));
    $ignored = array_values(array_filter(Intake::of($state)['blocks'], static fn(array $b): bool => $b['status'] === 'ignored'));
    same([[8, 8], [9, 12]], array_map(static fn(array $b): array => [$b['fromPage'], $b['toPage']], $ignored));
    same(['f2'], Intake::unclassifiedFiles($state));
    same('Комплект.pdf, стр. 2–7', Intake::label($state['documents']['f1'], $active[1]));
    same('Комплект.pdf, стр. 1', Intake::label($state['documents']['f1'], $active[0]));
});

test('a user block covers the whole file and is labelled with the file name', function (): void {
    $state = Intake::withUserBlock(intakeState(), 'f2', '04021');
    $active = Intake::activeBlocks($state);
    same(1, count($active));
    same(Intake::ORIGIN_USER, $active[0]['origin']);
    same('Инвойс.pdf', Intake::label($state['documents']['f2'], $active[0]));
});

test('removing one document of a bundle keeps the others; removing the last one releases the file', function (): void {
    $state = Intake::withClassification(intakeState(), 'f1', [
        ['fromPage' => 1, 'toPage' => 1, 'code' => '03011'],
        ['fromPage' => 2, 'toPage' => 12, 'code' => '04021'],
    ]);
    [$first, $second] = Intake::activeBlocks($state);
    $state['draft']['documents'][] = ['id' => Intake::recordId($first['id'])];
    $state['draft']['fieldStates']['document/' . Intake::recordId($first['id']) . '/number'] = ['userOwned' => true];
    [$state, $file] = Intake::removeBlock($state, $first['id']);
    same(null, $file);
    same([], $state['draft']['documents']);
    same([], $state['draft']['fieldStates']);
    same(true, Intake::of($state)['pending']);
    same([$second['id']], array_column(Intake::activeBlocks($state), 'id'));
    [$state, $file] = Intake::removeBlock($state, $second['id']);
    same('f1', $file);
    errorCode('INTAKE_BLOCK_UNKNOWN', static fn() => Intake::removeBlock($state, $second['id']));
    $state = Intake::forgetFiles($state, ['f1']);
    same([], Intake::of($state)['blocks']);
    same([], Intake::of($state)['classifiedFiles']);
});

test('migration turns typed files into user blocks, renames their graph 44 records and leaves untyped files unclassified', function (): void {
    $store = sessionFixture();
    $s = $store->create()['state'];
    unset($s['intake']);
    $s['documents'] = [
        'fa' => ['id' => 'fa', 'name' => 'Инвойс.pdf', 'pages' => 2, 'documentKind' => '04021', 'status' => 'recognized'],
        'fb' => ['id' => 'fb', 'name' => 'CMR.pdf', 'pages' => 1, 'documentKind' => '02015', 'status' => 'recognized'],
        'fc' => ['id' => 'fc', 'name' => 'Прочее.pdf', 'pages' => 3, 'documentKind' => null, 'status' => 'recognized'],
    ];
    $s['draft']['documents'] = [['id' => 'fm-doc-fa', 'kind' => '04021', 'number' => 'INV-1'], ['id' => 'manual-1', 'kind' => '09999']];
    $s['draft']['fieldStates']['document/fm-doc-fa/number'] = ['status' => 'manual', 'userOwned' => true];
    $m = Customs\Storage\SessionMigration::upgrade($s);
    $blockA = Intake::blockId('fa', 1, 2);
    same([$blockA, Intake::blockId('fb', 1, 1)], array_column(Intake::activeBlocks($m), 'id'));
    same(['fc'], Intake::unclassifiedFiles($m));
    same([Intake::recordId($blockA), 'manual-1'], array_column($m['draft']['documents'], 'id'));
    same(['status' => 'manual', 'userOwned' => true], $m['draft']['fieldStates']['document/' . Intake::recordId($blockA) . '/number']);
    truth(!isset($m['draft']['fieldStates']['document/fm-doc-fa/number']));
    same(false, Intake::of($m)['pending']);
    same($m['intake'], Customs\Storage\SessionMigration::upgrade($m)['intake']);
});
