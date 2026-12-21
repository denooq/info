<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Facts;
use Customs\Domain\GraphDefaults;
use Customs\Domain\ReviewValidator;

/** Errors of a validation with the given code, as «address|severity». */
function factErrors(array $state, string $code): array
{
    return array_values(array_map(fn(array $e): string => $e['address'] . '|' . $e['severity'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['code'] === $code)));
}

function unanswered(array $state, string ...$keys): array
{
    foreach ($keys as $key) unset($state['draft']['facts'][$key]);
    $state['draft']['graphsUnlocked'] = false;
    return $state;
}

test('a CMR with container numbers answers «Как товар пересекал границу?» from the document', function (): void {
    $s = unanswered(completeDraftState(), 'container');
    $s['draft']['declaration']['containerNumbers'] = ['MSKU1234565'];
    $s['draft']['fieldStates']['declaration/_/containerNumbers'] = [...Customs\Domain\DeclarationDate::meta('auto'), 'evidenceIds' => ['evidence-cmr']];
    $draft = GraphDefaults::apply($s['draft']);
    same(['value' => 'yes', 'source' => 'document', 'evidenceIds' => ['evidence-cmr']], $draft['facts']['container']);
    same('1', Customs\Domain\Graph31::containerFlag($draft));
    // A default answer yields to the document as well; the user's answer does not.
    $s['draft']['facts']['container'] = ['value' => 'no', 'source' => 'default', 'evidenceIds' => []];
    same('document', GraphDefaults::apply($s['draft'])['facts']['container']['source']);
    $s['draft']['facts']['container'] = ['value' => 'no', 'source' => 'user', 'evidenceIds' => []];
    same('no', GraphDefaults::apply($s['draft'])['facts']['container']['value']);
});

test('graph 39 reads the quota answer of its own goods item; «Неизвестно» is REVIEW of graph 39 and closes the calculation', function (): void {
    $s = completeDraftState(2);
    $s['draft']['facts']['quota:goods-1'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    $draft = GraphDefaults::apply($s['draft']);
    same([true, false], [$draft['goods'][0]['hasQuota'], $draft['goods'][1]['hasQuota']]);
    $s['draft']['facts']['quota:goods-2'] = ['value' => 'unknown', 'source' => 'user', 'evidenceIds' => []];
    same(['goods/goods-2/hasQuota|blocking'], factErrors($s, 'FACT_UNKNOWN'));
    truth(!(new ReviewValidator())->validate($s)['valid']);
});

test('«Неизвестно» for the container, the deferral and the payment confirmation puts graphs 19, 48 and B to REVIEW', function (): void {
    $s = completeDraftState();
    foreach (['container', 'delay', 'paid'] as $key) $s['draft']['facts'][$key] = ['value' => 'unknown', 'source' => 'user', 'evidenceIds' => []];
    same(['graph/19/_|blocking', 'graph/48/_|blocking', 'graph/B/_|blocking'], factErrors($s, 'FACT_UNKNOWN'));
    $draft = GraphDefaults::apply($s['draft']);
    same([null, null], [$draft['declaration']['deferment'], $draft['declaration']['paymentFactsAvailable']]);
    // «В контейнере» without numbers asks for them in graph 19.
    $s['draft']['facts']['container'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    same(['graph/19/_|blocking'], factErrors($s, 'CONTAINER_REQUIRED'));
    $s['draft']['facts']['paid'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    same(true, GraphDefaults::apply($s['draft'])['declaration']['paymentFactsAvailable']);
});

test('tabs: documents first, then the questions; the graph tabs open together and stay open when a question appears later', function (): void {
    // Only a question the documents cannot answer by default waits: transit with a transit declaration 09013 in the set.
    $s = completeDraftState();
    $s['draft']['documents'][] = ['id' => 'doc-transit', ...(new Customs\Domain\Draft(new Customs\Domain\Registry()))->row('document'), 'kind' => '09013'];
    $s = unanswered($s, 'transit');
    $s['phase'] = 'documents';
    same(['questions' => 'locked', 'graphs' => 'locked'], array_intersect_key(Facts::access($s), ['questions' => 1, 'graphs' => 1]));
    $s['phase'] = 'reviewing';
    $access = Facts::access($s);
    same(['wait', 'locked', 'Ответьте на вопросы на вкладке «Опросник»'], [$access['questions'], $access['graphs'], $access['reason']]);
    same(['fact/transit|blocking'], factErrors($s, 'FACT_REQUIRED'));
    // «Неизвестно» is an answer: the graph tabs open.
    $s['draft']['facts']['transit'] = ['value' => 'unknown', 'source' => 'user', 'evidenceIds' => []];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['ok', 'open'], [Facts::access($s)['questions'], Facts::access($s)['graphs']]);
    // A new goods item gets «Нет» for the quota of graph 39 by default: nothing waits, the graph tabs stay open.
    $s['draft']['goods'][] = ['id' => 'goods-2', ...(new Customs\Domain\Draft(new Customs\Domain\Registry()))->row('goods')];
    same(['ok', 'open'], [Facts::access($s)['questions'], Facts::access($s)['graphs']]);
    same([], factErrors($s, 'FACT_REQUIRED'));
    // A declaration question that appears later puts «Опросник» back to waiting; the graph tabs stay open.
    unset($s['draft']['facts']['transit']);
    same(['wait', 'open'], [Facts::access($s)['questions'], Facts::access($s)['graphs']]);
});

test('an answer that excludes filled graphs needs a confirmation; then graph 19 and the containers of graph 31 are cleared', function (): void {
    $s = completeDraftState();
    $s['draft']['facts']['container'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    $s['draft']['declaration']['containerNumbers'] = ['MSKU1234565'];
    $s['draft']['goods'][0]['containerNumbers'] = ['MSKU1234565'];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(['Графа 19 · Контейнер', 'Графа 31 · блок 3 «Контейнеры»'], Facts::exclusions($s['draft'], 'container', 'no'));
    try { Facts::set($s, 'container', 'no', false); truth(false); } catch (Customs\Http\ApiError $e) { same('FACT_EXCLUDES', $e->errorCode); }
    $changed = Facts::set($s, 'container', 'no', true);
    $draft = GraphDefaults::apply($changed['draft']);
    same([[], [], [], '0'], [$draft['declaration']['containerNumbers'], $draft['containers'], $draft['goods'][0]['containerNumbers'], Customs\Domain\Graph31::containerFlag($draft)]);
    same(['value' => 'no', 'source' => 'user', 'evidenceIds' => []], $draft['facts']['container']);
});

test('DTS questions are on the «Опросник» tab with «Нет» by default; 7b and 7c open after «Да» in 7a and need an answer (VAL-DTS-03)', function (): void {
    $questions = array_column(Facts::questions(GraphDefaults::apply((new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty())), null, 'key');
    same(['no', 'default', true], [$questions['dtsRelatedParties']['value'], $questions['dtsRelatedParties']['source'], $questions['dtsRelatedParties']['available']]);
    same([null, false], [$questions['dtsRelationInfluence']['value'], $questions['dtsRelationInfluence']['available']]);
    $s = completeDraftState();
    try { Facts::set($s, 'dtsRelationInfluence', 'yes', false); truth(false); } catch (Customs\Http\ApiError $e) { same('FACT_UNAVAILABLE', $e->errorCode); }
    $s = Facts::set($s, 'dtsRelatedParties', 'yes', false);
    $s['draft']['declaration']['dtsRelationInfluence'] = $s['draft']['declaration']['dtsCloseToTestValue'] = null;
    same(['declaration/_/dtsRelationInfluence|blocking', 'declaration/_/dtsCloseToTestValue|blocking'], factErrors($s, 'REQUIRED'));
    $s = Facts::set(Facts::set($s, 'dtsRelationInfluence', 'no', false), 'dtsCloseToTestValue', 'no', false);
    same([], factErrors($s, 'REQUIRED'));
});

test('an old session keeps its answers: graph 19 flag, «Да/Нет» of graph 39 and the payment switch become facts', function (): void {
    $s = completeDraftState(2);
    unset($s['draft']['facts'], $s['draft']['graphsUnlocked']);
    $s['draft']['goods'][0]['hasQuota'] = true; $s['draft']['fieldStates']['goods/goods-1/hasQuota'] = Customs\Domain\DeclarationDate::meta('manual');
    $s['draft']['declaration']['paymentFactsAvailable'] = false; $s['draft']['declaration']['deferment'] = null;
    $s['draft']['declaration']['containerNumbers'] = [];
    $draft = Facts::migrate($s['draft']);
    same(['no', 'default'], [$draft['facts']['container']['value'], $draft['facts']['container']['source']]);
    same(['yes', 'user'], [$draft['facts']['quota:goods-1']['value'], $draft['facts']['quota:goods-1']['source']]);
    same('no', $draft['facts']['paid']['value']);
    // The deferral was never answered: «Нет» by default, the graph tabs of the old session stay open.
    same(['no', 'default'], [$draft['facts']['delay']['value'], $draft['facts']['delay']['source']]);
    same([true, []], [$draft['graphsUnlocked'], Facts::unanswered($draft)]);
});
