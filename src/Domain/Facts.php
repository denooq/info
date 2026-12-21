<?php
declare(strict_types=1);
namespace Customs\Domain;

use Customs\Http\ApiError;

/**
 * Facts of the declaration that the documents may not contain (prod DT-Facts, section 7): every question is asked once,
 * on the «Опросник» tab, and the graphs that depend on a fact read its answer.
 *
 * Answers live in `draft.facts` under «fact» or «fact:goodsId» with their source: document, user or default.
 * The DTS questionnaire 7a–9b keeps its answers in the declaration fields and is shown on the same tab.
 */
final class Facts
{
    public const YES_NO_UNKNOWN = [['value' => 'yes', 'label' => 'Да'], ['value' => 'no', 'label' => 'Нет'], ['value' => 'unknown', 'label' => 'Неизвестно']];

    /** MVP subset of the facts dictionary for IM 40: level, question, answers and the graphs that read the answer. */
    public const DEFINITIONS = [
        'container' => ['level' => 'declaration', 'question' => 'Как товар пересекал границу?', 'graphs' => ['19', '31'],
            'options' => [['value' => 'yes', 'label' => 'в контейнере'], ['value' => 'no', 'label' => 'без контейнера'], ['value' => 'unknown', 'label' => 'неизвестно']]],
        'delay' => ['level' => 'declaration', 'question' => 'Предоставлена отсрочка или рассрочка платежей?', 'graphs' => ['48', 'B'],
            'options' => [['value' => 'no', 'label' => 'нет'], ['value' => 'deferral', 'label' => 'отсрочка'], ['value' => 'installment', 'label' => 'рассрочка'], ['value' => 'unknown', 'label' => 'неизвестно']]],
        'paid' => ['level' => 'declaration', 'question' => 'Есть подтверждение уплаты платежей?', 'graphs' => ['B'], 'options' => self::YES_NO_UNKNOWN],
        'transit' => ['level' => 'declaration', 'question' => 'Был ли транзит непосредственно перед текущим помещением?', 'graphs' => ['21'], 'options' => self::YES_NO_UNKNOWN],
        // RK WTO commitments (Decision 257 p.4, CROSS-13): one rate type for the whole DT; asked only when goods are in the list.
        'wto' => ['level' => 'declaration', 'question' => 'Применить ставки ввозных пошлин ВТО Республики Казахстан вместо ставок ЕТТ ЕАЭС?', 'graphs' => ['33', '47'], 'options' => [['value' => 'yes', 'label' => 'Да, ставки ВТО РК'], ['value' => 'no', 'label' => 'Нет, ставки ЕТТ ЕАЭС']]],
        'quota' => ['level' => 'goods', 'question' => 'Нужна квота на этот товар?', 'graphs' => ['39'], 'options' => self::YES_NO_UNKNOWN],
        // Graph 31 subfields 31.4, 31.13, 31.15 (DT-Facts §6): answered in block «Марки и маркировка» of the goods item.
        'exciseStamps' => ['level' => 'goods', 'question' => 'Товар маркируется акцизными марками или учётно-контрольными знаками?', 'graphs' => ['31'], 'options' => self::YES_NO_UNKNOWN],
        'marking' => ['level' => 'goods', 'question' => 'Товар подлежит маркировке средствами идентификации?', 'graphs' => ['31'], 'options' => self::YES_NO_UNKNOWN],
        'traceable' => ['level' => 'goods', 'question' => 'Товар подлежит прослеживаемости?', 'graphs' => ['31'], 'options' => self::YES_NO_UNKNOWN],
    ];

    /** DTS questionnaire 7a–9b (DT-DTS): «Нет» by default; 7b and 7c only after «Да» in 7a. */
    public const DTS = ['dtsRelatedParties' => '7а', 'dtsRelationInfluence' => '7б', 'dtsCloseToTestValue' => '7в', 'dtsBuyerRestrictions' => '8а', 'dtsSaleConditions' => '8б', 'dtsRoyalties' => '9а', 'dtsResaleProceeds' => '9б'];
    public const DTS_FOLLOW_UPS = ['dtsRelationInfluence', 'dtsCloseToTestValue'];

    /** Goods facts of graph 31 => the goods flag that opens the subfield. */
    public const GOODS_SUBFIELDS = ['exciseStamps' => 'hasExciseStamps', 'marking' => 'hasMarking', 'traceable' => 'isTraceable'];
    /** Subfields that an answer other than «Да» excludes. */
    private const SUBFIELD_VALUES = ['exciseStamps' => ['exciseStamps'], 'marking' => ['markingCodes'], 'traceable' => ['traceQuantity', 'traceUnit'], 'quota' => ['quotaRemainder', 'quotaUnit', 'quotaWriteOff']];
    private const SUBFIELD_TITLES = ['exciseStamps' => 'Графа 31 · акцизные марки', 'marking' => 'Графа 31 · коды маркировки', 'traceable' => 'Графа 31 · прослеживаемость', 'quota' => 'Графа 39 · квота'];

    public static function key(string $fact, ?string $goodsId = null): string { return $goodsId === null ? $fact : $fact . ':' . $goodsId; }

    /** Keys of the active facts of the draft, with their definition and goods item. @return array<string,array{fact:string,goodsId:?string}> */
    public static function active(array $draft): array
    {
        $active = [];
        foreach (self::DEFINITIONS as $fact => $definition) {
            if ($fact === 'wto' && self::wtoGoods($draft) === []) continue;
            if ($definition['level'] === 'declaration') $active[$fact] = ['fact' => $fact, 'goodsId' => null];
            else foreach ($draft['goods'] as $goods) $active[self::key($fact, $goods['id'])] = ['fact' => $fact, 'goodsId' => $goods['id']];
        }
        return $active;
    }

    /** Numbers of the goods items whose TN VED code has a reduced RK WTO rate on the calculation date. @return list<int> */
    public static function wtoGoods(array $draft): array
    {
        $numbers = [];
        $catalogue = new TariffCatalogue();
        foreach (array_values($draft['goods'] ?? []) as $index => $goods)
            if (is_string($goods['commodityCode'] ?? null) && $catalogue->wto($goods['commodityCode'], $draft['declaration']['calculationDate'] ?? null) !== null) $numbers[] = $index + 1;
        return $numbers;
    }

    /** The rate type of the DT for the Keden XML: WTO only when the declarant chose the RK WTO rates. */
    public static function rateType(array $draft): string
    {
        return isset(self::active($draft)['wto']) && self::value($draft, 'wto') === 'yes' ? 'WTO' : 'ETT';
    }

    public static function answer(array $draft, string $key): ?array
    {
        $answer = $draft['facts'][$key] ?? null;
        return is_array($answer) && is_string($answer['value'] ?? null) ? $answer : null;
    }

    public static function value(array $draft, string $fact, ?string $goodsId = null): ?string
    {
        return self::answer($draft, self::key($fact, $goodsId))['value'] ?? null;
    }

    /** Keys of active facts without an answer; the DTS questions always have one (default «Нет»). @return list<string> */
    public static function unanswered(array $draft): array
    {
        return array_values(array_filter(array_keys(self::active($draft)), fn(string $key): bool => self::answer($draft, $key) === null));
    }

    /**
     * Unanswered questions of the «Опросник» tab: the declaration level only. A goods question (quota) is answered in its
     * graph on «Товары», because a new TN VED code there can change it; it blocks the calculation, not the graph tabs.
     * @return list<string>
     */
    public static function tabUnanswered(array $draft): array
    {
        return array_values(array_filter(self::unanswered($draft), fn(string $key): bool => !str_contains($key, ':')));
    }

    /**
     * Part of GraphDefaults: facts found in the documents become answers with the document as source, the answers are
     * written into the fields the graphs read, and the graph tabs open once every active question has an answer.
     */
    public static function apply(array $draft): array
    {
        if (!array_key_exists('facts', $draft)) return $draft;
        $draft['facts'] = is_array($draft['facts']) ? $draft['facts'] : [];
        $active = self::active($draft);
        // Answers of goods items that no longer exist are dropped.
        foreach (array_keys($draft['facts']) as $key) if (!isset($active[$key])) unset($draft['facts'][$key]);
        self::fromDocuments($draft);
        foreach ($draft['goods'] as $index => $goods) {
            $quota = self::value($draft, 'quota', $goods['id']);
            $draft['goods'][$index]['hasQuota'] = $quota === 'yes' ? true : ($quota === 'no' ? false : null);
            $draft['fieldStates'][Draft::address('goods', $goods['id'], 'hasQuota')] = self::fieldMeta($draft, self::key('quota', $goods['id']));
            foreach (self::GOODS_SUBFIELDS as $fact => $key) {
                // Without lists of excise, marked and traceable goods the answer is «Нет» by default; the user may change it.
                $answer = self::answer($draft, self::key($fact, $goods['id']));
                if ($answer === null) $draft['facts'][self::key($fact, $goods['id'])] = $answer = ['value' => 'no', 'source' => 'default', 'evidenceIds' => []];
                $draft['goods'][$index][$key] = $answer['value'] === 'yes';
                // A default answer is a profile value: the item stays empty for the merger until documents fill it.
                $draft['fieldStates'][Draft::address('goods', $goods['id'], $key)] = ($answer['source'] ?? null) === 'default' ? DeclarationDate::meta('profile') : self::meta($draft, self::key($fact, $goods['id']));
            }
        }
        $draft['keden']['rateType'] = self::rateType($draft);
        // Keden header (no UI, graph 54 is filled automatically): the clearing office of graph 30, who fills the DT.
        $draft['keden']['officeCode'] ??= $draft['declaration']['locationOfficeCode'] ?? null;
        $draft['keden']['fillerType'] ??= ($draft['declaration']['representativeUsed'] ?? null) === true ? 'FILLER_CUSTOMS_REPRESENTATIVE' : 'FILLER_DECLARANT';
        $draft['keden']['filledBy'] ??= 'EMPLOYEE';
        $paid = self::value($draft, 'paid');
        $draft['declaration']['paymentFactsAvailable'] = $paid === 'yes' ? true : ($paid === 'no' ? false : null);
        $draft['fieldStates']['declaration/_/paymentFactsAvailable'] = self::fieldMeta($draft, 'paid');
        $delay = self::value($draft, 'delay');
        $draft['declaration']['deferment'] = in_array($delay, ['deferral', 'installment'], true) ? true : ($delay === 'no' ? false : null);
        $draft['fieldStates']['declaration/_/deferment'] = self::fieldMeta($draft, 'delay');
        if (self::tabUnanswered($draft) === []) $draft['graphsUnlocked'] = true;
        return $draft;
    }

    /** Container numbers of the CMR, the quota and the deferral found by recognition answer the question with the document as source. */
    private static function fromDocuments(array &$draft): void
    {
        $numbers = (array) ($draft['declaration']['containerNumbers'] ?? []);
        $current = self::answer($draft, 'container');
        $evidence = $draft['fieldStates']['declaration/_/containerNumbers']['evidenceIds'] ?? [];
        if ($numbers !== [] && ($current === null || in_array($current['source'], ['document', 'default'], true))) $draft['facts']['container'] = ['value' => 'yes', 'source' => 'document', 'evidenceIds' => array_values($evidence)];
        elseif ($numbers === [] && ($current['source'] ?? null) === 'document') unset($draft['facts']['container']);
        // Transit (DT-Facts §6, DT-21 RULE-21-01): without a transit declaration 09013 in the set the answer is «Нет» by
        // default; with one the question is asked, since the document alone does not prove the transit right before.
        $transitDocument = in_array(CompactGraphs::TRANSIT_DOCUMENT, array_map(fn(array $d): string => (string) ($d['kind'] ?? ''), $draft['documents'] ?? []), true);
        $transit = self::answer($draft, 'transit');
        if (!$transitDocument && ($transit === null || $transit['source'] === 'default')) $draft['facts']['transit'] = ['value' => 'no', 'source' => 'default', 'evidenceIds' => []];
        elseif ($transitDocument && ($transit['source'] ?? null) === 'default') unset($draft['facts']['transit']);
        // Without the declarant's choice the DT uses the ETT rates (one rate type for the DT, CROSS-13); the user may switch to WTO.
        if (isset(self::active($draft)['wto']) && self::answer($draft, 'wto') === null) $draft['facts']['wto'] = ['value' => 'no', 'source' => 'default', 'evidenceIds' => []];
        foreach ($draft['goods'] as $goods) self::fromField($draft, self::key('quota', $goods['id']), 'goods/' . $goods['id'] . '/hasQuota', $goods['hasQuota'] ?? null, fn(bool $v): string => $v ? 'yes' : 'no');
        self::fromField($draft, 'delay', 'declaration/_/deferment', $draft['declaration']['deferment'] ?? null, fn(bool $v): string => $v ? 'deferral' : 'no');
        // Graphs 19/31, 39, 48 and B: what the documents did not answer is «Нет» (no container, no quota, no deferral, no
        // payment proof) by default; a later document answer replaces it, the user's answer stays.
        $keys = ['container', 'delay', 'paid'];
        foreach ($draft['goods'] as $goods) $keys[] = self::key('quota', $goods['id']);
        foreach ($keys as $key) if (self::answer($draft, $key) === null) $draft['facts'][$key] = ['value' => 'no', 'source' => 'default', 'evidenceIds' => []];
    }

    /** A boolean field filled from a document (status not «fact», with evidence) answers its fact unless the user answered it; a default answer yields. */
    private static function fromField(array &$draft, string $key, string $address, mixed $value, callable $answer): void
    {
        $meta = $draft['fieldStates'][$address] ?? [];
        if (!is_bool($value) || ($meta['status'] ?? null) === 'fact' || ($meta['evidenceIds'] ?? []) === []) return;
        $current = self::answer($draft, $key);
        if ($current !== null && !in_array($current['source'], ['document', 'default'], true)) return;
        $draft['facts'][$key] = ['value' => $answer($value), 'source' => 'document', 'evidenceIds' => array_values($meta['evidenceIds'])];
    }

    /** Meta of the field an answer writes: a default answer is a profile value, so the merger still treats the item as empty. */
    private static function fieldMeta(array $draft, string $key): array
    {
        return (self::answer($draft, $key)['source'] ?? null) === 'default' ? DeclarationDate::meta('profile') : self::meta($draft, $key);
    }

    private static function meta(array $draft, string $key): array
    {
        $answer = self::answer($draft, $key);
        return [...DeclarationDate::meta('fact'), 'evidenceIds' => $answer['evidenceIds'] ?? []];
    }

    /** Graphs whose data an answer would exclude (they go to OMIT). @return list<string> */
    public static function exclusions(array $draft, string $key, string $value): array
    {
        if ($key === 'container' && $value !== 'yes' && ((array) ($draft['declaration']['containerNumbers'] ?? []) !== [] || ($draft['containers'] ?? []) !== []))
            return ['Графа 19 · Контейнер', 'Графа 31 · блок 3 «Контейнеры»'];
        if ($key === 'paid' && $value !== 'yes' && ($draft['payments'] ?? []) !== []) return ['Графа B · сведения об уплате'];
        [$fact, $goodsId] = array_pad(explode(':', $key, 2), 2, null);
        if ($goodsId !== null && isset(self::SUBFIELD_VALUES[$fact]) && $value !== 'yes')
            foreach ($draft['goods'] as $goods) if ($goods['id'] === $goodsId) foreach (self::SUBFIELD_VALUES[$fact] as $field) if (!Conditions::missing($goods[$field] ?? null)) return [self::SUBFIELD_TITLES[$fact]];
        return [];
    }

    /** The user's answer; an answer that excludes filled data needs `exclude` (confirmed in a Modal). */
    public static function set(array $state, string $key, string $value, bool $exclude): array
    {
        $draft = $state['draft'];
        if (isset(self::DTS[$key])) {
            if (!in_array($value, ['yes', 'no'], true)) throw new ApiError('FACT_VALUE', 'Выберите «Да» или «Нет».', 422);
            if (in_array($key, self::DTS_FOLLOW_UPS, true) && ($draft['declaration']['dtsRelatedParties'] ?? null) !== true) throw new ApiError('FACT_UNAVAILABLE', 'Вопросы 7б и 7в доступны при ответе «Да» на вопрос 7а.', 422);
            $draft['declaration'][$key] = $value === 'yes';
            $draft['fieldStates']['declaration/_/' . $key] = DeclarationDate::meta('manual');
            $state['draft'] = $draft;
            return $state;
        }
        $active = self::active($draft)[$key] ?? throw new ApiError('FACT_UNKNOWN', 'Такого вопроса нет.', 422);
        if (!in_array($value, array_column(self::DEFINITIONS[$active['fact']]['options'], 'value'), true)) throw new ApiError('FACT_VALUE', 'Выберите один из вариантов ответа.', 422);
        $excluded = self::exclusions($draft, $key, $value);
        if ($excluded !== [] && !$exclude) throw new ApiError('FACT_EXCLUDES', 'Ответ исключит данные граф: ' . implode(', ', $excluded) . '.', 409, ['graphs' => $excluded]);
        if ($excluded !== [] && $key === 'container') {
            $draft['declaration']['containerNumbers'] = [];
            $draft['declaration']['containerSizes'] = [];
            $draft['containers'] = [];
            foreach ($draft['goods'] as $index => $goods) { $draft['goods'][$index]['containerNumbers'] = []; $draft['goods'][$index]['containerLoads'] = []; }
            foreach (array_keys($draft['fieldStates']) as $address) if (str_starts_with($address, 'container/') || preg_match('#^(declaration/_/container(Numbers|Sizes)|goods/[^/]+/container(Numbers|Loads))$#', $address)) $draft['fieldStates'][$address] = DeclarationDate::meta('manual');
        }
        if ($excluded !== [] && $key === 'paid') $draft['payments'] = [];
        [$fact, $goodsId] = array_pad(explode(':', $key, 2), 2, null);
        if ($excluded !== [] && $goodsId !== null && isset(self::SUBFIELD_VALUES[$fact]))
            foreach ($draft['goods'] as $index => $goods) if ($goods['id'] === $goodsId) foreach (self::SUBFIELD_VALUES[$fact] as $field) { $draft['goods'][$index][$field] = null; $draft['fieldStates'][Draft::address('goods', $goodsId, $field)] = DeclarationDate::meta('manual'); }
        $draft['facts'][$key] = ['value' => $value, 'source' => 'user', 'evidenceIds' => []];
        $state['draft'] = $draft;
        return $state;
    }

    /** Questions of the «Опросник» tab for the session view. */
    public static function questions(array $draft): array
    {
        $result = [];
        foreach (self::active($draft) as $key => $item) {
            $definition = self::DEFINITIONS[$item['fact']];
            $answer = self::answer($draft, $key);
            $excludes = [];
            foreach ($definition['options'] as $option) { $graphs = self::exclusions($draft, $key, $option['value']); if ($graphs !== [] && $option['value'] !== ($answer['value'] ?? null)) $excludes[$option['value']] = $graphs; }
            $question = $item['fact'] === 'wto' ? $definition['question'] . ' В перечне ВТО товары № ' . implode(', ', self::wtoGoods($draft)) . '.' : $definition['question'];
            $result[] = ['key' => $key, 'fact' => $item['fact'], 'group' => $definition['level'], 'goodsId' => $item['goodsId'], 'question' => $question,
                'options' => $definition['options'], 'graphs' => $definition['graphs'], 'value' => $answer['value'] ?? null, 'source' => $answer['source'] ?? null,
                'evidenceIds' => $answer['evidenceIds'] ?? [], 'available' => true, 'excludes' => (object) $excludes];
        }
        $related = ($draft['declaration']['dtsRelatedParties'] ?? null) === true;
        foreach (self::DTS as $key => $number) {
            $field = (new Registry())->field('declaration.' . $key);
            $value = $draft['declaration'][$key] ?? null;
            $status = $draft['fieldStates']['declaration/_/' . $key]['status'] ?? null;
            $result[] = ['key' => $key, 'fact' => $key, 'group' => 'dts', 'goodsId' => null, 'question' => preg_replace('/^\S+\.\s*/u', '', (string) $field['label']), 'number' => $number,
                'options' => [['value' => 'yes', 'label' => 'Да'], ['value' => 'no', 'label' => 'Нет']], 'graphs' => ['ДТС'],
                'value' => is_bool($value) ? ($value ? 'yes' : 'no') : null, 'source' => is_bool($value) ? ($status === 'manual' ? 'user' : 'default') : null,
                'evidenceIds' => [], 'available' => !in_array($key, self::DTS_FOLLOW_UPS, true) || $related, 'excludes' => (object) []];
        }
        return $result;
    }

    /** Old sessions: graph 19 flag, the «Да/Нет» of graph 39, the payment and deferral switches become answers (SessionMigration). */
    public static function migrate(array $draft): array
    {
        $draft['facts'] = [];
        $source = fn(string $address): string => in_array($draft['fieldStates'][$address]['status'] ?? null, ['manual', 'selected'], true) ? 'user' : ((($draft['fieldStates'][$address]['evidenceIds'] ?? []) !== []) ? 'document' : 'default');
        $numbers = (array) ($draft['declaration']['containerNumbers'] ?? []);
        $draft['facts']['container'] = ['value' => $numbers !== [] ? 'yes' : 'no', 'source' => $numbers !== [] ? $source('declaration/_/containerNumbers') : 'default', 'evidenceIds' => []];
        foreach ($draft['goods'] ?? [] as $goods) if (is_bool($goods['hasQuota'] ?? null)) $draft['facts'][self::key('quota', $goods['id'])] = ['value' => $goods['hasQuota'] ? 'yes' : 'no', 'source' => $source('goods/' . $goods['id'] . '/hasQuota'), 'evidenceIds' => []];
        if (is_bool($draft['declaration']['paymentFactsAvailable'] ?? null)) $draft['facts']['paid'] = ['value' => $draft['declaration']['paymentFactsAvailable'] ? 'yes' : 'no', 'source' => $source('declaration/_/paymentFactsAvailable'), 'evidenceIds' => []];
        if (is_bool($draft['declaration']['deferment'] ?? null)) $draft['facts']['delay'] = ['value' => $draft['declaration']['deferment'] ? 'deferral' : 'no', 'source' => $source('declaration/_/deferment'), 'evidenceIds' => []];
        // The graph tabs of an old session were already open: a question left without an answer only puts «Опросник» to waiting.
        $draft['graphsUnlocked'] = true;
        return self::apply($draft);
    }

    /**
     * Access to the tabs (prod DT-Validation, «Доступ»): «Документы» → «Опросник» → graph tabs together → «Расчёт и печать».
     * A question that appears later puts «Опросник» back to waiting; the graph tabs stay open.
     */
    public static function access(array $state): array
    {
        $reviewed = in_array($state['phase'] ?? '', ['reviewing', 'calculation', 'calculated'], true);
        $draft = GraphDefaults::apply($state['draft']);
        $open = $reviewed && ($draft['graphsUnlocked'] ?? true) === true;
        $waiting = self::tabUnanswered($draft) !== [];
        return [
            'questions' => !$reviewed ? 'locked' : ($waiting ? 'wait' : 'ok'),
            'graphs' => $open ? 'open' : 'locked',
            'reason' => !$reviewed ? 'Загрузите и распознайте документы на вкладке «Документы»' : ($open ? null : 'Ответьте на вопросы на вкладке «Опросник»'),
        ];
    }
}
