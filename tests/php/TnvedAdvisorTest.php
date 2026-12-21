<?php
declare(strict_types=1);

use Customs\AI\TnvedAdvisor;
use Customs\Domain\CompactGraphs;
use Customs\Domain\Draft;
use Customs\Domain\Registry;
use Customs\FieldMapping\MappingProvider;

/** A provider that answers with a fixed JSON and keeps the requests it got. */
function tnvedProvider(array|Closure $answer): MappingProvider
{
    return new class($answer) implements MappingProvider {
        public array $requests = [];
        public function __construct(private readonly array|Closure $answer) {}
        public function name(): string { return 'fake'; }
        public function model(): string { return 'fake-model'; }
        public function complete(string $system, string $user): array
        {
            $this->requests[] = json_decode($user, true);
            $json = $this->answer instanceof Closure ? ($this->answer)(json_decode($user, true)) : $this->answer;
            return ['json' => $json, 'usage' => ['prompt_tokens' => 1], 'model' => 'fake-model'];
        }
    };
}

function glueState(): array
{
    $state = sessionFixture()->create()['state'];
    $state['draft']['goods'][0]['description'] = 'Клей';
    return $state;
}

test('the TNVED advisor sends catalogue candidates by name and document code and keeps only a code from them', function (): void {
    $state = glueState();
    $state['draft']['goods'][0]['commodityCode'] = '35069100';
    $invented = new TnvedAdvisor(tnvedProvider(['goods' => [['id' => 'G1', 'code' => '9999999999']]]));
    $requests = $invented->requests($state);
    same(1, count($requests)); same('Клей', $requests[0]['properties']['description']); same(['35069100'], $requests[0]['documentCodes']);
    truth(isset($requests[0]['candidates']['3506910000']));
    same([], $invented->advise($requests)['advice']['goods-1']['variants']);
    $provider = tnvedProvider(['goods' => [['id' => 'G1', 'code' => '3506 91 000 0']]]);
    $result = (new TnvedAdvisor($provider))->advise($requests);
    same([['code' => '3506910000', 'reason' => 'Подобран по наименованию товара']], $result['advice']['goods-1']['variants']);
    // Internal ids do not go to the model; candidate codes go as strings.
    same('G1', $provider->requests[0]['goods'][0]['id']); same('string', gettype($provider->requests[0]['goods'][0]['candidates'][0]['code']));
});

test('identical goods items are asked once', function (): void {
    $state = glueState();
    $copy = $state['draft']['goods'][0]; $copy['id'] = 'goods-2'; $state['draft']['goods'][] = $copy;
    $provider = tnvedProvider(['goods' => [['id' => 'G1', 'code' => '3506910000']]]);
    $advisor = new TnvedAdvisor($provider);
    $state['draft']['goods'][0]['commodityCode'] = $state['draft']['goods'][1]['commodityCode'] = '35069100';
    $result = $advisor->advise($advisor->requests($state));
    same(1, count($provider->requests[0]['goods']));
    same('3506910000', $result['advice']['goods-2']['variants'][0]['code']);
});

test('the code is filled in, kept by reconcile, and a manual choice or another description is respected', function (): void {
    $state = glueState(); $state['draft']['goods'][0]['commodityCode'] = '35069100';
    $advisor = new TnvedAdvisor(tnvedProvider(['goods' => [['id' => 'G1', 'code' => '3506910000']]]));
    $state = TnvedAdvisor::apply($state, $advisor->advise($advisor->requests($state)));
    $address = 'goods/goods-1/commodityCode';
    same('3506910000', $state['draft']['goods'][0]['commodityCode']);
    same('reference', $state['draft']['fieldStates'][$address]['status']); same('ai', $state['draft']['fieldStates'][$address]['tnved']['status']);
    $state = (new \Customs\AI\CandidateMerger(new Registry()))->reconcile($state);
    $state = (new \Customs\Domain\TnvedSuggestions())->apply($state);
    same('3506910000', $state['draft']['goods'][0]['commodityCode']);
    $rows = CompactGraphs::tnvedRows($state, $state['draft']['goods'][0]);
    truth($rows[0]['current']); same('Подобран по наименованию товара', $rows[0]['reason']);
    // A manual code stays on a new pick.
    $state = (new Draft(new Registry()))->edit($state, 'goods.commodityCode', 'goods-1', '3506100000');
    $state = (new \Customs\Domain\TnvedSuggestions())->apply($state, ['goods-1']);
    $state = TnvedAdvisor::apply($state, $advisor->advise($advisor->requests($state)));
    same('3506100000', $state['draft']['goods'][0]['commodityCode']); same('manual', $state['draft']['fieldStates'][$address]['status']);
    // Another description resets the picked code.
    $fresh = glueState(); $fresh['draft']['goods'][0]['commodityCode'] = '35069100';
    $fresh = TnvedAdvisor::apply($fresh, $advisor->advise($advisor->requests($fresh)));
    $fresh = (new Draft(new Registry()))->edit($fresh, 'goods.description', 'goods-1', 'Этилацетат');
    $fresh = (new \Customs\Domain\TnvedSuggestions())->apply($fresh, ['goods-1']);
    truth($fresh['draft']['goods'][0]['commodityCode'] !== '3506910000');
});

test('no variants or a failed model leave the code empty with a message and do not stop the recognition', function (): void {
    $state = glueState();
    $none = new TnvedAdvisor(tnvedProvider(['goods' => [['id' => 'G1', 'code' => null]]]));
    $applied = TnvedAdvisor::apply($state, $none->advise($none->requests($state)));
    same(null, $applied['draft']['goods'][0]['commodityCode']); same('ai_none', $applied['draft']['fieldStates']['goods/goods-1/commodityCode']['tnved']['status']);
    $failing = new TnvedAdvisor(new class implements MappingProvider {
        public function name(): string { return 'fake'; }
        public function model(): string { return 'fake'; }
        public function complete(string $system, string $user): array { throw new \Customs\Http\ApiError('MISTRAL_TEMPORARY', 'нет связи', 503); }
    });
    $result = $failing->advise($failing->requests($state));
    same([], $result['advice']); same('MISTRAL_TEMPORARY', $result['error']['code']);
    same(null, TnvedAdvisor::apply($state, $result)['draft']['goods'][0]['commodityCode']);
    // A current ten-digit code of the catalogue is kept; the explicit command asks anyway.
    $state['draft']['goods'][0]['commodityCode'] = '3506910000';
    same([], $none->requests($state)); same(1, count($none->requests($state, null, true)));
    // Nothing to ask without a description.
    $state['draft']['goods'][0]['description'] = '';
    same([], $none->requests($state));
});

test('parts of the machines of the set are offered to every goods item, with the names of the set', function (): void {
    $parts = array_column((new \Customs\Domain\TnvedCatalogue())->partsOf('8470'), 'code');
    truth(in_array('8473299000', $parts, true));
    $state = sessionFixture()->create()['state'];
    $state['draft']['goods'][0]['description'] = 'Кассовый аппарат';
    $board = $state['draft']['goods'][0]; $board['id'] = 'goods-2'; $board['description'] = 'Плата клавиатуры DP150'; $state['draft']['goods'][] = $board;
    $provider = tnvedProvider(['goods' => []]);
    $advisor = new TnvedAdvisor($provider);
    $requests = $advisor->requests($state);
    $boardRequest = array_values(array_filter($requests, static fn(array $r): bool => $r['goodsId'] === 'goods-2'))[0];
    truth(isset($boardRequest['candidates']['8473299000']));
    $advisor->advise($requests);
    same(['Кассовый аппарат', 'Плата клавиатуры DP150'], $provider->requests[0]['setGoods']);
});
