<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\Draft;
use Customs\Domain\Registry;
use Customs\Domain\TariffDefaults;

function tnvedState(string $code): array
{
    $s = completeDraftState();
    $goods = &$s['draft']['goods'][0];
    $goods['commodityCode'] = $code;
    foreach ([...Customs\Domain\TariffEngine::OPERANDS, 'tariffFromCatalogue', 'tariffConfirmed', 'additionalUnit', 'additionalUnitRequired', 'additionalQuantity'] as $key) { $goods[$key] = null; unset($s['draft']['fieldStates']['goods/goods-1/'.$key]); }
    unset($goods);
    return (new TariffDefaults())->apply($s);
}

function tnvedItem(array $state): array
{
    foreach ((new CompactGraphs())->project($state) as $item) if ($item['graphId'] === '33' && $item['entityId'] === 'goods-1') return $item;
    throw new RuntimeException('No graph 33');
}

test('graph 33 carries the table of codes: the current one first with its name, duty and additional unit (UI-11)', function (): void {
    $rows = tnvedItem(tnvedState('3702319100'))['tnved'];
    same(true, count($rows) >= 1 && count($rows) <= 5);
    same('3702319100', $rows[0]['code']);
    same(true, $rows[0]['current']);
    same(true, $rows[0]['fullName'] !== '');
    same(true, $rows[0]['rate'] !== null);
    same(true, $rows[0]['units'] !== null);
});

test('a new code drops the graph 41 unit to the first allowed one and repeats the rate check (Q41, DT-TNVED)', function (): void {
    $model = new Draft(new Registry());
    $s = tnvedState('3702319100');
    same('796', $s['draft']['goods'][0]['additionalUnit']);
    $s = $model->edit($s, 'goods.tariffConfirmed', 'goods-1', false);
    same(false, $s['draft']['goods'][0]['tariffConfirmed']);
    $s['draft']['goods'][0]['commodityCode'] = '2915310000';
    $s = (new TariffDefaults())->apply($s);
    same(null, $s['draft']['goods'][0]['additionalUnit']);
    same(true, $s['draft']['goods'][0]['tariffConfirmed']);
    same('profile', $s['draft']['fieldStates']['goods/goods-1/tariffConfirmed']['status']);
    // Without a code change the user's «Нет» stays.
    $s = $model->edit($s, 'goods.tariffConfirmed', 'goods-1', false);
    $s = (new TariffDefaults())->apply($s);
    same(false, $s['draft']['goods'][0]['tariffConfirmed']);
});
