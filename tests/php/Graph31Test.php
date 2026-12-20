<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Draft;
use Customs\Domain\Entities;
use Customs\Domain\Graph31;
use Customs\Domain\GraphDefaults;
use Customs\Domain\Registry;

function graph31Item(array $state, string $graphId, ?string $entityId = null): array
{
    foreach ((new Customs\Domain\CompactGraphs())->project($state) as $item) if ($item['graphId'] === $graphId && $item['entityId'] === $entityId) return $item;
    throw new RuntimeException('No graph '.$graphId);
}

test('package names of the documents map to the packaging catalog codes', function (): void {
    same('CT', Graph31::packageCode('CARTON'));
    same('CT', Graph31::packageCode('cartoon boxes'));
    same('CT', Graph31::packageCode('ct'));
    same('BX', Graph31::packageCode('Коробка'));
    same('PX', Graph31::packageCode('PALLETS'));
    same('8A', Graph31::packageCode('wooden pallet'));
    same('BG', Graph31::packageCode('bags'));
    same('PX', Graph31::packageCode('что-то непонятное', 'pallet'));
    same(null, Graph31::packageCode('что-то непонятное'));
    same(null, Graph31::packageCode(''));
    same('CT', Graph31::packageCode('A Cartoon Box'));
});

test('the DT40 reference files give the packaging and container catalogs', function (): void {
    $lists = Registry::resource('catalogs')['lists'];
    same(364, count($lists['packages']));
    same(188, count($lists['containerTypes']), '187 types and «сведения отсутствуют»');
    same(19, count($lists['containerLengths']));
    same(17, count($lists['containerSizes']));
    same(2, count($lists['containerLoads']));
});

test('an older session: the graph 19 flag read as a container and a package name become rows', function (): void {
    $s = completeDraftState();
    $s['draft']['declaration']['containerNumbers'] = ['1'];
    $s['draft']['goods'][0]['containerNumbers'] = ['1'];
    $s['draft']['goods'][0]['packageKind'] = 'A Cartoon Box';
    $s['draft']['goods'][0]['packageQuantity'] = 1;
    $s['draft']['goods'][0]['palletKind'] = null;
    unset($s['draft']['containers'], $s['draft']['packages']);
    $s['draft'] = Customs\Storage\SessionMigration::withoutPackageGroups($s['draft']);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same([], $s['draft']['containers']);
    same([], $s['draft']['declaration']['containerNumbers']);
    same([], $s['draft']['goods'][0]['containerNumbers']);
    same(false, $s['draft']['declaration']['container']);
    $rows = Graph31::packages($s['draft'], 'goods-1');
    same([['CT', 1, 'A Cartoon Box']], array_map(fn($r) => [$r['code'], $r['quantity'], $r['sourceName']], $rows));
});

test('container codes come from an ISO size-type or a size with a type; unknown parts are 00', function (): void {
    same(['4', '5', 'G1'], Graph31::containerCodes('MSKU1234567 45G1'));
    same(['4', '5', 'GP'], Graph31::containerCodes("1x40'HC"));
    same(['2', '2', 'GP'], Graph31::containerCodes('20 GP'));
    same(['00', '00', '00'], Graph31::containerCodes('контейнер'));
});

test('graph 19 rows are built from the recognised numbers; the list and the flag follow the rows', function (): void {
    $s = completeDraftState(2);
    $s['draft']['declaration']['containerNumbers'] = ['MSKU1234567', 'TGHU7654321'];
    $s['draft']['declaration']['containerSizes'] = ['MSKU1234567 40HC', 'TGHU7654321 20GP'];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(2, count($s['draft']['containers']));
    $rows = array_column($s['draft']['containers'], null, 'number');
    same(['4', '5', 'GP'], [$rows['MSKU1234567']['lengthCode'], $rows['MSKU1234567']['sizeCode'], $rows['MSKU1234567']['typeCode']]);
    same('2', $rows['TGHU7654321']['lengthCode']);
    same('1', Graph31::containerFlag($s['draft']));
    same(true, $s['draft']['declaration']['container']);
    // Applying again changes nothing.
    $again = GraphDefaults::apply($s['draft']);
    same($s['draft']['containers'], $again['containers']);
    // Renaming a container keeps the goods links and loads.
    $s['draft']['goods'][0]['containerNumbers'] = ['MSKU1234567'];
    $s['draft']['goods'][1]['containerNumbers'] = ['MSKU1234567', 'TGHU7654321'];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['MSKU1234567:2'], $s['draft']['goods'][0]['containerLoads']);
    same(['MSKU1234567:2', 'TGHU7654321:1'], $s['draft']['goods'][1]['containerLoads']);
    $model = new Draft(new Registry());
    $s = $model->edit($s, 'container.number', $rows['MSKU1234567']['id'], 'mscu 0000001');
    same(['MSCU0000001', 'TGHU7654321'], $s['draft']['declaration']['containerNumbers']);
    same(['MSCU0000001'], $s['draft']['goods'][0]['containerNumbers']);
    same(['MSCU0000001:2'], $s['draft']['goods'][0]['containerLoads']);
    errorCode('CONTAINER_DUPLICATE', fn() => $model->edit($s, 'container.number', $rows['TGHU7654321']['id'], 'MSCU0000001'));
    errorCode('FIELD_CATALOG', fn() => $model->edit($s, 'container.typeCode', $rows['TGHU7654321']['id'], 'ZZ'));
    errorCode('CONTAINER_LOAD', fn() => $model->edit($s, 'goods.containerLoads', 'goods-1', ['TGHU7654321:1']));
    $s = $model->edit($s, 'goods.containerLoads', 'goods-1', ['MSCU0000001:1']);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['MSCU0000001:1'], $s['draft']['goods'][0]['containerLoads'], 'A load set by the user stays');
    // Removing a container row drops the number everywhere; with no rows graph 19 is 0.
    $entities = new Entities(new Registry());
    foreach ($s['draft']['containers'] as $row) $s = $entities->change($s, ['scope' => 'container', 'action' => 'remove', 'id' => $row['id']]);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same([], $s['draft']['declaration']['containerNumbers']);
    same([], $s['draft']['goods'][1]['containerNumbers']);
    same('0', Graph31::containerFlag($s['draft']));
    same(Graph31::NO_CONTAINER, Graph31::containerText($s['draft'], $s['draft']['goods'][0]));
    // A container added by hand starts with «сведения отсутствуют».
    $s = $entities->change($s, ['scope' => 'container', 'action' => 'add']);
    same(['00', '00', '00'], [$s['draft']['containers'][0]['lengthCode'], $s['draft']['containers'][0]['sizeCode'], $s['draft']['containers'][0]['typeCode']]);
});

test('air transport keeps the container sizes unknown', function (): void {
    $s = completeDraftState();
    foreach ($s['draft']['transports'] as &$row) if ($row['stage'] === 'border') $row['mode'] = '40';
    unset($row);
    $s['draft']['fieldStates']['transport/transport-border/mode'] = Customs\Domain\DeclarationDate::meta('manual');
    $s['draft']['declaration']['containerNumbers'] = ['AKE12345AB'];
    $s['draft']['declaration']['containerSizes'] = ['AKE12345AB 20GP'];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['00', '00'], [$s['draft']['containers'][0]['lengthCode'], $s['draft']['containers'][0]['sizeCode']]);
});

test('package rows are seeded once from the document names and the graph 31 text has three blocks', function (): void {
    $s = completeDraftState();
    $g =& $s['draft']['goods'][0];
    foreach (['tradeMark','model','article','grade','standard','material','composition','characteristics','productionDate'] as $key) $g[$key] = null;
    $g['description'] = 'Клей'; $g['purpose'] = 'для дерева'; $g['manufacturer'] = 'ACME'; $g['brand'] = 'ACME';
    $g['packageKind'] = 'CARTONS'; $g['packageQuantity'] = 3; $g['palletKind'] = 'PALLET'; $g['palletQuantity'] = 1;
    $g['descriptionQuantity'] = '120'; $g['descriptionUnit'] = 'ШТ';
    unset($g);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    $rows = Graph31::packages($s['draft'], 'goods-1');
    same([['package', 'CT', 3], ['pallet', 'PX', 1]], array_map(fn($r) => [$r['kind'], $r['code'], $r['quantity']], $rows));
    $text = Graph31::text($s['draft'], $s['draft']['goods'][0]);
    truth(str_starts_with($text, '1. КЛЕЙ (ДЛЯ ДЕРЕВА) ТОВАРНЫЙ ЗНАК ОТСУТСТВУЕТ МАРКА ACME МОДЕЛЬ ОТСУТСТВУЕТ'), $text);
    truth(str_contains($text, 'КОЛИЧЕСТВО 120 ШТ'), $text);
    truth(str_contains($text, '2. 3 CT-3, 1/PX'), $text);
    truth(!str_contains($text, '3.'), 'No container block when graph 19 = 0');
    // The user removes a row: the next defaults do not bring it back.
    $s = (new Entities(new Registry()))->change($s, ['scope' => 'package', 'action' => 'remove', 'id' => $rows[1]['id']]);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(1, count(Graph31::packages($s['draft'], 'goods-1')));
    // A package added by hand belongs to the goods item; the code must come from the catalog.
    $s = (new Entities(new Registry()))->change($s, ['scope' => 'package', 'action' => 'add', 'goodsId' => 'goods-1', 'kind' => 'tara']);
    $tara = Graph31::packages($s['draft'], 'goods-1', 'tara')[0];
    errorCode('FIELD_CATALOG', fn() => (new Draft(new Registry()))->edit($s, 'package.code', $tara['id'], 'QQQ'));
    $s = (new Draft(new Registry()))->edit($s, 'package.code', $tara['id'], 'DR');
    $s = (new Draft(new Registry()))->edit($s, 'package.quantity', $tara['id'], '2');
    same('DR', Graph31::taraText($s['draft'], $s['draft']['goods'][0]));
    $s = (new Entities(new Registry()))->change($s, ['scope' => 'package', 'action' => 'add', 'goodsId' => 'goods-1', 'kind' => 'tara']);
    $s = (new Draft(new Registry()))->edit($s, 'package.code', Graph31::packages($s['draft'], 'goods-1', 'tara')[1]['id'], 'BX');
    same('DR,BX', Graph31::taraText($s['draft'], $s['draft']['goods'][0]));
    truth(str_contains(Graph31::text($s['draft'], $s['draft']['goods'][0]), ' 2.1. DR,BX'));
    truth(!str_contains(Graph31::packagingText($s['draft'], $s['draft']['goods'][0]), 'DR'));
    // Removing the goods item drops its packages.
    $s = (new Entities(new Registry()))->change($s, ['scope' => 'goods', 'action' => 'add']);
    $s = (new Entities(new Registry()))->change($s, ['scope' => 'goods', 'action' => 'remove', 'id' => 'goods-1']);
    same([], $s['draft']['packages']);
});

test('graph 31 is projected as four blocks (marks included); it waits only for the description', function (): void {
    $s = completeDraftState();
    $item = graph31Item($s, '31', 'goods-1');
    same('blocks', $item['kind']);
    same(['description', 'packaging', 'container', 'marks'], array_column($item['blocks'], 'id'));
    same(['Описание', 'Упаковка', 'Контейнер', 'Марки и маркировка'], array_column($item['blocks'], 'title'));
    same(Graph31::NO_CONTAINER, $item['blocks'][2]['value']);
    $s['draft']['goods'][0]['description'] = null;
    same('missing', graph31Item($s, '31', 'goods-1')['status']);
    same('0', graph31Item($s, '19')['value']);
    same('0 — ' . Graph31::NO_CONTAINER, graph31Item($s, '19')['hint']);
});

test('the packaging kind follows the package rows; nothing found means «Без упаковки» with the places', function (): void {
    $s = completeDraftState(2);
    $s['draft']['goods'][0]['packageKind'] = 'A Cartoon Box'; $s['draft']['goods'][0]['packageQuantity'] = 1; $s['draft']['goods'][0]['palletKind'] = null;
    $s['draft']['goods'][1]['packageKind'] = null; $s['draft']['goods'][1]['palletKind'] = null; $s['draft']['goods'][1]['packageQuantity'] = 1;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['package'], $s['draft']['goods'][0]['packageKinds']);
    same(false, $s['draft']['goods'][0]['noPackage']);
    same([], $s['draft']['goods'][1]['packageKinds']);
    same(true, $s['draft']['goods'][1]['noPackage']);
    same('profile', $s['draft']['fieldStates']['goods/goods-2/packageKinds']['status']);
    same('1 БЕЗ УПАКОВКИ', Graph31::packagingText($s['draft'], $s['draft']['goods'][1]));
    $packaging = graph31Item($s, '31', 'goods-1')['blocks'][1];
    same(['goods.packageQuantity', 'goods.packageKinds'], array_column($packaging['inputs'], 'fieldId'));
    same(['package'], $packaging['inputs'][1]['value']);
});

test('partly filled places are not entered: a saved value is dropped and block 2 holds only places and packaging', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['partialPlaceCount'] = 1; $s['draft']['fieldStates']['goods/goods-1/partialPlaceCount'] = ['status' => 'manual'];
    $s['draft'] = Customs\Storage\SessionMigration::withoutRemovedFields($s['draft']);
    truth(!array_key_exists('partialPlaceCount', $s['draft']['goods'][0]));truth(!isset($s['draft']['fieldStates']['goods/goods-1/partialPlaceCount']));
    truth(!in_array('goods.partialPlaceCount', array_column((new Registry())->fields(), 'id'), true));
    $s['draft']['goods'][0]['packageKind'] = 'CARTONS'; $s['draft']['goods'][0]['packageQuantity'] = 34;
    $s['draft']['goods'][0]['palletKind'] = null;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    $row = Graph31::packages($s['draft'], 'goods-1')[0];
    $s = (new Draft(new Registry()))->edit($s, 'package.code', $row['id'], 'CT');
    $s = (new Draft(new Registry()))->edit($s, 'package.quantity', $row['id'], '3');
    same('34 CT-3', Graph31::packagingText($s['draft'], $s['draft']['goods'][0]));
});
