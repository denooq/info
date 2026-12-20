<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\ReviewValidator;

// Graphs 35/38 as one card of requisites (DT-35-38 §8, UI-04): gross, net and the mass without packaging (38.2).
function massCard(array $state): array
{
    foreach ((new CompactGraphs())->project($state) as $item) if ($item['graphId'] === '35' && $item['entityId'] === 'goods-1') return $item;
    throw new RuntimeException('No graph 35');
}

test('graph 35/38 is one card: «брутто / нетто», the mass without packaging as the third value', function (): void {
    $s = completeDraftState();
    $item = massCard($s);
    same('popup-fields', $item['kind']);
    same(['goods.grossMass', 'goods.netMass', 'goods.massWithoutPackage'], array_column($item['popupInputs'], 'fieldId'));
    same('27860,000 / 24480,000', $item['value']);
    $s['draft']['goods'][0]['massWithoutPackage'] = '24000';
    same('27860,000 / 24480,000 / 24000,000', massCard($s)['value']);
});

test('EX-35: graph 38 prints the mass without packaging after «/» when it is known', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['massWithoutPackage'] = '24000';
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $m = (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$calculation, 'consistent' => true]]);
    same(['27860,000', '24480,000/24000,000'], [$m['goods'][0]['grossMass'], $m['goods'][0]['netMass']]);
});

test('VAL-35-01: gross below net and a mass without packaging above net are errors at their fields', function (): void {
    $rules = fn(array $s): array => array_values(array_map(fn(array $e): string => $e['rule'].'|'.$e['address'], array_filter((new ReviewValidator())->validate($s)['errors'], fn(array $e): bool => ($e['rule'] ?? null) === 'VAL-35-01')));
    $s = completeDraftState();
    same([], $rules($s));
    $s['draft']['goods'][0]['massWithoutPackage'] = '25000';
    same(['VAL-35-01|goods/goods-1/massWithoutPackage'], $rules($s));
    $s['draft']['goods'][0]['massWithoutPackage'] = null; $s['draft']['goods'][0]['grossMass'] = '20000';
    same(['VAL-35-01|goods/goods-1/grossMass'], $rules($s));
});
