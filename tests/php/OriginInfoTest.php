<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\ReviewValidator;

// Graph 33.3 (code of additional information) and graph 34b (preferential origin), DT-33-41 and DT-34.
function originRules(array $state): array
{
    return array_values(array_map(fn(array $e): string => $e['rule'].'|'.$e['message'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === '34' && isset($e['rule']))));
}

function originEditor(array $state, string $graphId): array
{
    foreach ((new CompactGraphs())->project($state) as $item) if ($item['graphId'] === $graphId && $item['entityId'] === 'goods-1') return $item;
    throw new RuntimeException('No graph '.$graphId);
}

test('graph 34 offers 34b next to 34a and graph 33 offers 33.3; both stay optional without a preference', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['preferentialOrigin'] = null; $s['draft']['goods'][0]['additionalInfoCode'] = null;
    same(['goods.originCountry', 'goods.preferentialOrigin'], array_column(originEditor($s, '34')['inputs'], 'fieldId'));
    same(true, in_array('goods.additionalInfoCode', array_column(originEditor($s, '33')['inputs'], 'fieldId'), true));
    same([], originRules($s));
});

test('VAL-34-01: a duty preference needs 34b and a document of origin in graph 44', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['preferenceDuty'] = 'РП'; $s['draft']['goods'][0]['preferentialOrigin'] = null;
    $s['draft']['documents'] = array_values(array_filter($s['draft']['documents'], fn(array $r): bool => !preg_match('/^060(1[1-9]|20)$/D', (string) $r['kind'])));
    same(['VAL-34-01|Проверьте происхождение и преференцию: укажите код преференциального происхождения (34b).'], originRules($s));
    $s['draft']['goods'][0]['preferentialOrigin'] = 'CN';
    same(['VAL-34-01|Проверьте происхождение и преференцию: в графе 44 нет документа о происхождении товара.'], originRules($s));
    $s['draft']['documents'][] = ['id' => 'doc-origin', 'kind' => '06011', 'number' => 'CT-1 123', 'date' => '2026-12-01', 'goodsIds' => ['goods-1'], 'documentIds' => []];
    same([], originRules($s));
});

test('EX-33/34: the print shows 33.3 after the code and 34b after the country', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['additionalInfoCode'] = '0001'; $s['draft']['goods'][0]['preferentialOrigin'] = 'CN';
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $m = (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$calculation, 'consistent' => true]]);
    same(['0001', 'CN'], [$m['goods'][0]['additionalInfo'], $m['goods'][0]['preferentialOrigin']]);
});
