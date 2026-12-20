<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Draft;
use Customs\Domain\Facts;
use Customs\Domain\GraphDefaults;
use Customs\Domain\Graph31;
use Customs\Domain\Registry;

test('graph 31 subfields 31.4, 31.13, 31.15 (task 6.2): «Нет» by default, open after «Да», printed with their numbers', function (): void {
    $s = completeDraftState();
    $id = $s['draft']['goods'][0]['id'];
    foreach (['exciseStamps', 'markingCodes', 'traceQuantity', 'traceUnit'] as $key) $s['draft']['goods'][0][$key] = null;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['no', 'default'], [$s['draft']['facts']['exciseStamps:'.$id]['value'], $s['draft']['facts']['exciseStamps:'.$id]['source']]);
    same(false, $s['draft']['goods'][0]['hasExciseStamps']);
    same([], Graph31::marks($s['draft']['goods'][0]));
    foreach (['exciseStamps', 'marking', 'traceable'] as $fact) $s = Facts::set($s, $fact.':'.$id, 'yes', false);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    $rules = fn(array $state): array => array_values(array_filter(array_map(fn(array $e): string => $e['address'], array_filter((new Customs\Domain\ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['graphId'] === '31' && $e['code'] === 'REQUIRED'))));
    same(true, in_array('graph/31/'.$id, $rules($s), true));
    $draft = new Draft(new Registry());
    foreach (['goods.exciseStamps' => 'АА 0000001–0000100, 100', 'goods.markingCodes' => '0104600439931256', 'goods.traceQuantity' => '12', 'goods.traceUnit' => '796'] as $field => $value) $s = $draft->edit($s, $field, $id, $value);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['4' => 'АА 0000001–0000100, 100', '13' => '0104600439931256', '15' => '12 796'], Graph31::marks($s['draft']['goods'][0]));
    truth(str_contains(Graph31::text($s['draft'], $s['draft']['goods'][0]), '4. АА 0000001–0000100, 100 13. 0104600439931256 15. 12 796'), Graph31::text($s['draft'], $s['draft']['goods'][0]));
    // «Нет» with filled stamps asks to exclude them; after the confirmation the stamps are cleared.
    errorCode('FACT_EXCLUDES', fn() => Facts::set($s, 'exciseStamps:'.$id, 'no', false));
    $s = Facts::set($s, 'exciseStamps:'.$id, 'no', true);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(null, $s['draft']['goods'][0]['exciseStamps']);
    same(false, isset(Graph31::marks($s['draft']['goods'][0])['4']));
});
