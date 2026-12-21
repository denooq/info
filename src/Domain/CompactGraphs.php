<?php
declare(strict_types=1);
namespace Customs\Domain;

use Customs\Http\ApiError;

/** Compact presentation is additive: it never destroys the extracted facts. */
final class CompactGraphs
{
    public function project(array $state): array
    {
        $state['draft'] = GraphDefaults::apply($state['draft']);
        $draft = $state['draft']; $result = []; $registry = new Registry();
        foreach ((new GraphEditors())->data()['graphs'] as $editor) {
            $graph = (new GraphRegistry())->graph($editor['graphId']);
            $rows = $editor['scope'] === 'goods' ? $draft['goods'] : [null];
            foreach ($rows as $goods) {
                $id = $goods['id'] ?? null; $address = self::address($graph['id'], $id);
                // Graphs edited in their windows or blocks are composed from the fields; an old saved text does not stand.
                $saved = $editor['editorKind'] === 'blocks' ? null : ($draft['graphTexts'][$address] ?? null);
                $value = $saved['value'] ?? $this->value($draft, $graph, $state, $goods);
                $evidence = $saved['evidenceIds'] ?? $this->evidence($draft, $graph, $id);
                $evidence = array_values(array_filter($evidence, fn($key) => isset($state['evidence'][$key])));
                $choices = $editor['editorKind']==='documents'?$this->documentChoices($state,$id):(in_array($editor['editorKind'], ['text','code-text','signature'], true) ? $this->choices($state, $graph, $id) : []);
                if($saved===null&&in_array($editor['editorKind'],['text','code-text','signature'],true)&&!Conditions::missing($value)) {
                    [$manual,$newConflict]=$this->legacyManual($draft,$graph,$id);
                    if($manual)$saved=['value'=>$value,'status'=>'manual','evidenceIds'=>$evidence,'reviewedCandidateIds'=>$newConflict?[]:array_column($choices,'id')];
                }
                // The pipeline selects every field by document priority, so the composed draft value stands; alternatives stay as choices.
                $selectedByPriority = isset($state['fieldMapping']) && $saved === null && $editor['editorKind'] !== 'documents' && !Conditions::missing($value);
                if (!$selectedByPriority && $saved === null && $editor['editorKind']!=='documents' && count($choices) === 1) { $value = $choices[0]['value']; $evidence = $choices[0]['evidenceIds']; }
                if (!$selectedByPriority && $saved === null && $editor['editorKind']!=='documents' && count($choices) > 1) $value = null;
                $inputs = [];
                $popup = [];
                foreach ([...$editor['visibleInputs'], ...($editor['popupFields'] ?? [])] as $position => $fieldId) {
                    $field = $registry->field($fieldId);
                    $sourceGraph = $graph;
                    if ($graph['id'] === '15') $sourceGraph = (new GraphRegistry())->graph('15a');
                    foreach ((new GraphRegistry())->rows($draft, $sourceGraph, $field) as $row) {
                        if ($field['scope'] === 'goods' && $editor['scope'] === 'goods' && $row['id'] !== $id) continue;
                        $entityId = $field['scope'] === 'declaration' ? null : $row['id'];
                        $inputAddress = Draft::address($field['scope'], $entityId, $field['key']);
                        $input = ['fieldId'=>$fieldId,'entityId'=>$entityId,'address'=>$inputAddress,'value'=>$draft['invalidInputs'][$inputAddress]['raw'] ?? $row[$field['key']] ?? null,'required'=>Conditions::evaluate($field['requiredWhen'], $row)];
                        if ($position < count($editor['visibleInputs'])) $inputs[] = $input; else $popup[] = $input;
                    }
                }
                $pending = $graph['calculationStage'] === 'result' && !$this->current($state);
                $status = $editor['editorKind'] === 'inactive' ? 'not_applicable' : ($pending ? 'pending_calculation' : (Conditions::missing($value) && $inputs === [] ? 'missing' : ($saved['status'] ?? 'auto')));
                if ($saved === null && count($choices) > 1) $status = $selectedByPriority ? ($this->fieldConflict($draft, $graph, $id) ? 'conflict' : 'auto') : 'conflict';
                if ($saved !== null) foreach ($choices as $choice) if (!in_array($choice['id'], $saved['reviewedCandidateIds'] ?? [], true) && $choice['value'] !== $saved['value']) $status = 'conflict';
                if($editor['editorKind']==='documents'&&$choices!==[])$status='conflict';
                $currentValue=$saved['value']??$value;
                if(($saved!==null||$editor['editorKind']==='documents')&&$status==='conflict'&&$currentValue!==''&&$currentValue!==null&&!in_array($currentValue,array_column($choices,'value'),true))$choices[]=['id'=>'graph-manual-'.hash('sha256',$address.$currentValue),'value'=>$currentValue,'label'=>'Сохранённое значение','evidenceIds'=>$evidence,'kind'=>'manual'];
                // A filled graph is not a conflict: other document variants stay selectable in the source window.
                if($status==='conflict'&&$editor['editorKind']!=='documents'&&!Conditions::missing($currentValue)&&trim((string)$currentValue)!=='')$status=$saved['status']??'auto';
                if($saved!==null&&($saved['status']??'')==='selected'&&$evidence===[]&&$status!=='conflict')$status='manual';
                $origin = $saved === null && $status === 'auto' && $evidence === [] ? $this->origin($draft, $graph, $id) : null;
                $result[] = ['graphId'=>$graph['id'],'entityId'=>$id,'address'=>$address,'kind'=>$editor['editorKind'],'value'=>$value,'status'=>$status,'origin'=>$origin,'mirrorOf'=>null,'evidenceIds'=>$evidence,'inputs'=>$inputs,'choices'=>$choices,'error'=>$saved['error'] ?? null];
                if ($editor['editorKind'] === 'popup-fields') $result[array_key_last($result)]['popupInputs'] = $popup;
                if ($graph['id'] === '19') $result[array_key_last($result)]['hint'] = Graph31::containerFlagText($draft);
                if ($graph['id'] === '33' && $goods !== null) $result[array_key_last($result)]['tnved'] = self::tnvedRows($state, $goods);
                if ($editor['editorKind'] === 'blocks') {
                    $blocks = $this->blocks($draft, $editor, $goods ?? []);
                    // Graph 31 waits only for the description; packaging and containers have their own checks.
                    $status = Conditions::missing($goods['description'] ?? null) ? 'missing' : 'auto';
                    $result[array_key_last($result)] = [...$result[array_key_last($result)], 'status'=>$status, 'blocks'=>$blocks, 'origin'=>null];
                }
            }
        }
        foreach ($result as &$item) if ($item['graphId'] === '41' && $item['entityId'] !== null) {
            $goods = array_column($draft['goods'], null, 'id')[$item['entityId']] ?? [];
            $item['value'] = self::unitText($goods) ?: $item['value'];
            $item['choices'] = self::unitChoices($goods);
            // The status was taken from the empty composed value: the graph waits only while a required unit or quantity is empty.
            $filled = ($goods['additionalUnitRequired'] ?? null) !== true || (!Conditions::missing($goods['additionalUnit'] ?? null) && !Conditions::missing($goods['additionalQuantity'] ?? null));
            if ($item['status'] === 'missing' && $filled) $item['status'] = 'auto';
        }
        unset($item);
        // Graph 29 without variants from the documents: the customs offices of the consignee city are offered, none is chosen.
        foreach ($result as &$item) if ($item['graphId'] === '29' && $item['choices'] === [] && Conditions::missing($item['value']) && !isset($draft['graphTexts'][$item['address']]))
            $item['choices'] = self::officeSuggestions($draft);
        unset($item);
        // Graphs 18/21: the format example follows the transport mode (graph 26 for 18, graph 25 for 21).
        foreach ($result as &$item) if ($item['entityId'] === null && in_array($item['graphId'], ['18','21'], true)) $item['hint'] = self::vehicleHint($this->transportRow($draft, $item['graphId'] === '18' ? 'arrival' : 'border')['mode'] ?? null);
        unset($item);
        return self::markSameAs14($this->mirror($draft, $result));
    }

    /** Graphs whose text is replaced by «см. графу 14 ДТ» when all their data equal graph 14 (Решение № 257, DT-08, DT-09). */
    public const SAME_AS_14 = ['8', '9'];
    public const SEE_14 = 'см. графу 14 ДТ';

    /** Graphs 8 and 9 carry `sameAs14` = their text equals graph 14 after whitespace and case normalization. */
    private static function markSameAs14(array $items): array
    {
        $graph14 = null;
        foreach ($items as $item) if ($item['graphId'] === '14' && $item['entityId'] === null) $graph14 = (string)($item['value'] ?? '');
        foreach ($items as &$item) if ($item['entityId'] === null && in_array($item['graphId'], self::SAME_AS_14, true))
            $item['sameAs14'] = $graph14 !== null && self::sameText((string)($item['value'] ?? ''), $graph14);
        unset($item);
        return $items;
    }

    /** Equal party texts: both filled and equal after collapsing whitespace and ignoring case. */
    public static function sameText(string $a, string $b): bool
    {
        $norm = fn(string $s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)) ?? $s);
        return $norm($a) !== '' && $norm($a) !== mb_strtolower(GraphProjection::UNAVAILABLE) && $norm($a) === $norm($b);
    }

    /** Graph ids (8, 9) that refer to graph 14 in this state. */
    public function sameAs14(array $state): array
    {
        $ids = [];
        foreach ($this->project($state) as $item) if (($item['sameAs14'] ?? false) === true) $ids[] = $item['graphId'];
        return $ids;
    }

    /** Customs offices whose name holds the consignee city (Latin spelling transliterated): graph 29 suggestions. */
    public static function officeSuggestions(array $draft): array
    {
        $city = null;
        foreach ($draft['parties'] ?? [] as $party) if (($party['role'] ?? null) === 'consignee' && is_string($party['city'] ?? null) && trim($party['city']) !== '') $city = $party['city'];
        if ($city === null) return [];
        $name = mb_strtoupper(trim(preg_replace('/^(Г\.|ГОРОД|CITY OF)\s*/iu', '', trim($city)) ?? $city));
        if (!preg_match('/\p{Cyrillic}/u', $name)) $name = self::cyrillic($name);
        $stem = mb_substr($name, 0, max(4, mb_strlen($name) - 1));
        if (mb_strlen($stem) < 4) return [];
        $choices = [];
        foreach (Registry::resource('catalogs')['lists']['customsOffices'] as $office) {
            if (!str_contains(mb_strtoupper((string) $office['label']), $stem)) continue;
            $value = $office['code'] . '; KZ; ' . $office['label'];
            $choices[] = ['id' => 'office-' . $office['code'], 'value' => $value, 'label' => 'Пост по городу получателя', 'evidenceIds' => [], 'kind' => 'suggestion', 'officeCode' => $office['code']];
        }
        return $choices;
    }

    /** Latin spelling of a Kazakh place name in Cyrillic: ALMATY → АЛМАТЫ, SHYMKENT → ШЫМКЕНТ, KOSTANAY → КОСТАНАЙ. */
    public static function cyrillic(string $latin): string
    {
        $text = mb_strtoupper($latin);
        $text = strtr($text, ['SHCH' => 'Щ', 'SH' => 'Ш', 'CH' => 'Ч', 'ZH' => 'Ж', 'KH' => 'Х', 'TS' => 'Ц', 'YA' => 'Я', 'YU' => 'Ю', 'YO' => 'Ё']);
        $text = preg_replace('/(?<=[AEIOUАЕИОУЯЮЁ])Y/u', 'Й', $text) ?? $text;
        return strtr($text, ['A' => 'А', 'B' => 'Б', 'C' => 'С', 'D' => 'Д', 'E' => 'Е', 'F' => 'Ф', 'G' => 'Г', 'H' => 'Х', 'I' => 'И', 'J' => 'Ж', 'K' => 'К', 'L' => 'Л', 'M' => 'М', 'N' => 'Н', 'O' => 'О', 'P' => 'П', 'Q' => 'К', 'R' => 'Р', 'S' => 'С', 'T' => 'Т', 'U' => 'У', 'V' => 'В', 'W' => 'У', 'X' => 'КС', 'Y' => 'Ы', 'Z' => 'З']);
    }

    /** Blocks of graph 31: description, packaging (with the package rows) and containers of the goods item. */
    private function blocks(array $draft, array $editor, array $goods): array
    {
        $registry = new Registry(); $result = [];
        foreach ($editor['blocks'] as $block) {
            $inputs = [];
            foreach ($block['fields'] as $fieldId) {
                $field = $registry->field($fieldId);
                $address = Draft::address('goods', $goods['id'] ?? null, $field['key']);
                $inputs[] = ['fieldId'=>$fieldId,'entityId'=>$goods['id'] ?? null,'address'=>$address,'value'=>$draft['invalidInputs'][$address]['raw'] ?? $goods[$field['key']] ?? null,'required'=>Conditions::evaluate($field['requiredWhen'], $goods),'label'=>$field['label']];
            }
            $value = match ($block['id']) { 'description' => Graph31::descriptionText($goods), 'packaging' => trim(Graph31::packagingText($draft, $goods) . (($tara = Graph31::taraText($draft, $goods)) !== '' ? ' 2.1. ' . $tara : '')), 'marks' => Graph31::marksText($goods), default => Graph31::containerText($draft, $goods) };
            $item = ['id'=>$block['id'],'title'=>$block['title'],'value'=>$value === '' ? null : $value,'inputs'=>$inputs];
            if ($block['id'] === 'packaging') $item['packages'] = Graph31::packages($draft, (string) ($goods['id'] ?? ''));
            if ($block['id'] === 'container') {
                $item['containerFlag'] = Graph31::containerFlag($draft);
                $item['containers'] = array_values($draft['containers'] ?? []);
                $item['selected'] = array_values((array) ($goods['containerNumbers'] ?? []));
                $item['loads'] = Graph31::loadMap((array) ($goods['containerLoads'] ?? []));
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * Graph => source graph: the graph repeats its source until the user saves its own text.
     * Graph 9 is the party of the deal (DT-09) and does not repeat graph 8; graphs 8 and 9 refer to graph 14 instead.
     */
    public const MIRRORS = ['14'=>'8', '21'=>'18'];

    /** A graph without its own saved text shows the source graph text; its own choices stay selectable. */
    private function mirror(array $draft, array $items): array
    {
        $byGraph = [];
        foreach ($items as $index => $item) if ($item['entityId'] === null) $byGraph[$item['graphId']] = $index;
        foreach (self::MIRRORS as $graphId => $sourceId) {
            if (!isset($byGraph[$graphId], $byGraph[$sourceId])) continue;
            $index = $byGraph[$graphId]; $item = $items[$index];
            if (isset($draft['graphTexts'][$item['address']])) continue;
            $source = $items[$byGraph[$sourceId]];
            if ((string)$graphId === '21') {
                // Graph 21 repeats graph 18 without trailers; empty for rail and post, only the vehicle count under transit.
                $border = self::borderFromArrival($draft);
                if ($border === null) { $items[$index] = [...$item, 'value'=>null, 'status'=>'not_applicable', 'origin'=>null, 'mirrorOf'=>$sourceId, 'evidenceIds'=>[], 'error'=>null]; continue; }
                $source['value'] = $border;
            }
            $missing = Conditions::missing($source['value']) || trim((string)$source['value']) === '';
            $items[$index] = [...$item, 'value'=>$missing ? null : $source['value'], 'status'=>$missing ? 'missing' : 'mirrored', 'origin'=>null, 'mirrorOf'=>$sourceId, 'evidenceIds'=>$missing ? [] : $source['evidenceIds'], 'error'=>null];
        }
        return $items;
    }

    /** Transport modes without an active vehicle at the border (graph 21 stays empty): rail and post. */
    public const NO_BORDER_VEHICLE_MODES = ['20','50'];
    /** Transit declaration: the goods moved under customs transit, graph 21 holds only the vehicle count. */
    public const TRANSIT_DOCUMENT = '09013';

    /**
     * Vehicles of a registration value: ";" separates vehicles, "/" a tractor from its trailers
     * ("944AKU11/994AQQ11;777ABC02" is a truck with a trailer and a second truck).
     * @return list<list<string>>
     */
    public static function vehicles(?string $registration): array
    {
        $result = [];
        foreach (preg_split('/\s*;\s*/u', trim((string)$registration)) ?: [] as $vehicle) {
            $parts = array_values(array_filter(array_map('trim', explode('/', $vehicle)), fn(string $part): bool => $part !== ''));
            if ($parts !== []) $result[] = $parts;
        }
        return $result;
    }

    /** Graph 21 derived from the arrival transport (graph 18) without trailers; null when graph 21 is not filled at all. */
    /** Graph 21 short form: the answer «Да» to the transit question (RULE-21-01). */
    public static function transitShort(array $draft): bool { return Facts::value($draft, 'transit') === 'yes'; }

    /** Graph 21 under transit: a saved full text gives its vehicle count; a saved number stays. */
    public static function shortCount(string $text): string
    {
        if (preg_match('/^\s*(\d+)\s*$/', $text, $m)) return $m[1];
        try { $parsed = self::parseVehicles($text); } catch (\Throwable) { return $text; }
        return (string) count(self::vehicles($parsed['vehicles']));
    }

    /** Goods location kinds kept in a register: the certificate number is the requisite of graph 30 (DT-30 §8). */
    public const LOCATION_REGISTERED = ['11','21','22','25','31','41','60','61','62','80'];
    /** Goods kept in a vehicle (code 52): «вид ТС:номер;номер» without spaces (DT-30 §2, g30_4). */
    public const LOCATION_VEHICLE = '52';

    /** Graph 30 as printed: the kind of place, the office and the requisite of that kind (DT-30 §2). */
    /** Graphs 35/38: «брутто / нетто» in kg with three decimals, the mass without packaging as the third value (DT-35-38 §8). */
    public static function massText(array $goods): ?string
    {
        $parts = array_map(fn($key) => ($goods[$key] ?? null) === null || $goods[$key] === '' ? null : str_replace('.', ',', MassNormalizer::format($goods[$key])), ['grossMass','netMass','massWithoutPackage']);
        if ($parts[0] === null && $parts[1] === null) return null;
        return implode(' / ', array_map(fn($part) => $part ?? '—', $parts[2] === null ? array_slice($parts, 0, 2) : $parts));
    }

    public static function locationText(array $d): ?string
    {
        $value = static fn(string $key): string => is_string($d[$key] ?? null) || is_int($d[$key] ?? null) ? trim((string) $d[$key]) : '';
        $code = $value('locationCode');
        $requisites = match (true) {
            $code === self::LOCATION_VEHICLE => [$value('locationVehicles') === '' ? '' : ($value('locationTransportMode') === '' ? '' : $value('locationTransportMode') . ':') . preg_replace('/\s*;\s*/', ';', $value('locationVehicles'))],
            $code === '99' => [$value('locationAddress'), $value('locationRegistration')],
            in_array($code, self::LOCATION_REGISTERED, true) => [$value('locationRegistration')],
            default => [$value('locationRegistration') !== '' ? $value('locationRegistration') : $value('locationAddress')],
        };
        $parts = array_values(array_filter([$code, $value('locationOfficeCode'), ...$requisites], static fn(string $part): bool => $part !== ''));
        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Graph 33 (UI-11, DT-TNVED «Карандаш»): up to five codes — the current one and the codes the documents propose —
     * with the full name, the reason, the duty rule and the additional units of the catalogue, and the official source.
     * @return list<array<string,mixed>>
     */
    public static function tnvedRows(array $state, array $goods): array
    {
        $address = Draft::address('goods', $goods['id'], 'commodityCode');
        $current = is_string($goods['commodityCode'] ?? null) ? $goods['commodityCode'] : null;
        $meta = $state['draft']['fieldStates'][$address] ?? [];
        $names = static function (array $evidenceIds) use ($state): string {
            $files = [];
            foreach ($evidenceIds as $id) { $name = $state['evidence'][$id]['documentName'] ?? null; if (is_string($name) && !in_array($name, $files, true)) $files[] = $name; }
            return $files === [] ? '' : 'Код в документе: ' . implode(', ', $files);
        };
        $rows = [];
        $add = static function (string $code, ?string $candidateId, array $evidenceIds, string $reason) use (&$rows, $current): void {
            if (isset($rows[$code]) || count($rows) >= 5) return;
            $entry = (new TnvedCatalogue())->entry($code);
            $tariff = $entry === null ? null : (new TariffCatalogue())->get($code);
            $rule = $tariff['duty']['base_rule'] ?? null;
            $rows[$code] = ['code' => $code, 'candidateId' => $candidateId, 'current' => $code === $current, 'valid' => $entry !== null,
                'fullName' => $entry['fullName'] ?? 'Кода нет в действующем справочнике ТН ВЭД', 'reason' => $reason, 'confidence' => null,
                'rate' => is_array($rule) ? TariffEngine::describe($rule) : ($tariff['duty']['raw_text'] ?? null),
                'units' => implode(', ', $tariff['units']['additional_unit_symbols'] ?? []) ?: null,
                'sourceUrl' => $entry['sourceUrl'] ?? null, 'page' => $entry['page'] ?? null, 'evidenceIds' => array_values($evidenceIds)];
        };
        // The code the TNVED advisor picked by the goods name (DT-TNVED «Соответствие»).
        $ai = [];
        foreach ($meta['tnved']['ai'] ?? [] as $variant) if (is_string($variant['code'] ?? null)) $ai[$variant['code']] = (string) ($variant['reason'] ?? '');
        $aiEvidence = static fn(string $code): array => array_values(array_filter([$state['evidence']['tnved-' . hash('sha256', (new TnvedCatalogue())->version() . $code)]['id'] ?? null]));
        if ($current !== null) $add($current, $meta['candidateId'] ?? null, $meta['evidenceIds'] ?? [], match ($meta['status'] ?? null) { 'manual', 'selected' => 'Выбран пользователем', default => ($ai[$current] ?? '') ?: ($names($meta['evidenceIds'] ?? []) ?: 'Подобран системой') });
        foreach ($ai as $code => $reason) $add((string) $code, null, $aiEvidence((string) $code), $reason ?: 'Подобран по наименованию товара');
        foreach ($state['candidates'] ?? [] as $candidate) {
            if (($candidate['address'] ?? null) !== $address || !($candidate['valid'] ?? false) || !is_string($candidate['value'] ?? null)) continue;
            $add($candidate['value'], $candidate['id'], $candidate['evidenceIds'] ?? [], $names($candidate['evidenceIds'] ?? []) ?: 'Предложен при распознавании');
        }
        return array_values($rows);
    }

    public static function borderFromArrival(array $draft): ?string
    {
        $rows = []; foreach ($draft['transports'] ?? [] as $row) $rows[$row['stage'] ?? ''] = $row;
        $arrival = $rows['arrival'] ?? []; $border = $rows['border'] ?? [];
        if (in_array((string)($border['mode'] ?? ''), self::NO_BORDER_VEHICLE_MODES, true)) return null;
        $vehicles = self::vehicles(is_string($arrival['registration'] ?? null) ? $arrival['registration'] : null);
        // After a confirmed transit only the number of active vehicles (no trailers) is written (RULE-21-01).
        if (self::transitShort($draft)) return $vehicles === [] ? null : (string)count($vehicles);
        $text = self::vehicleText([...$arrival, 'mode' => $border['mode'] ?? ($arrival['mode'] ?? null)], '21');
        return $text === '' ? null : $text;
    }

    /** Graph 41 as one field «количество/обозначение/код» with 6 decimals: «100.000000/ШТ./796», «/М/006» without a quantity. */
    /** Graph 36: the preference codes for fees, duty, excise and VAT written together ("ОО" + "ОО" + "Z" + "ОО" = "ООООZОО"). */
    public static function preferenceText(array $goods): ?string
    {
        $codes = array_map(fn($key) => (string) ($goods[$key] ?? ''), ['preferenceFee','preferenceDuty','preferenceExcise','preferenceVat']);
        return implode('', $codes) === '' ? null : implode('', $codes);
    }

    /** Graph 39: «remainder unit/write-off», e.g. «10000 М3/4000»; empty without a quota (DT-39 §2). */
    public static function quotaText(array $goods): ?string
    {
        if (($goods['hasQuota'] ?? null) !== true) return null;
        $remainder = (string) ($goods['quotaRemainder'] ?? ''); $writeOff = (string) ($goods['quotaWriteOff'] ?? '');
        $unit = is_string($goods['quotaUnit'] ?? null) && $goods['quotaUnit'] !== '' ? self::unitSymbol($goods['quotaUnit']) : '';
        if ($remainder === '' && $writeOff === '') return null;
        return trim($remainder . ' ' . $unit) . '/' . $writeOff;
    }

    public static function unitText(array $goods): string
    {
        $code = $goods['additionalUnit'] ?? null;
        if (!is_string($code) || $code === '') return '';
        $quantity = $goods['additionalQuantity'] ?? null;
        try { $quantity = $quantity === null || $quantity === '' ? '' : (string) \Brick\Math\BigDecimal::of((string) $quantity)->toScale(6, \Brick\Math\RoundingMode::HalfUp); }
        catch (\Throwable) { $quantity = (string) $quantity; }
        return $quantity . '/' . self::unitSymbol($code) . '/' . $code;
    }

    public static function unitSymbol(string $code): string
    {
        foreach (Registry::resource('catalogs')['lists']['nomenclatureUnits'] ?? [] as $unit) if (($unit['code'] ?? null) === $code) return (string) ($unit['symbol'] ?? $unit['label'] ?? $code);
        return $code;
    }

    /** Units the TN VED code allows for graph 41 other than the current one: choices of the arrow window. */
    public static function unitChoices(array $goods): array
    {
        $choices = [];
        foreach ($goods['_tariff']['units']['additional_unit_codes'] ?? [] as $code) {
            if ($code === ($goods['additionalUnit'] ?? null)) continue;
            $choices[] = ['id' => 'unit-' . $code, 'kind' => 'unit', 'value' => '/' . self::unitSymbol($code) . '/' . $code, 'label' => self::unitSymbol($code) . ' (' . $code . ')', 'unit' => $code, 'evidenceIds' => []];
        }
        return $choices;
    }

    /** Rail cars carry no registration country in graph 18. */
    public const NO_COUNTRY_MODES = ['20'];

    /**
     * Graphs 18 and 21 as one field: "count:ids, country". "/" joins a tractor and its trailers, ";" separates vehicles;
     * graph 18 counts every id, graph 21 only the tractors ("2:944AKU11/994AQQ11, KZ" -> "1:944AKU11, KZ").
     */
    public static function vehicleText(array $row, string $graphId): string
    {
        $vehicles = self::vehicles(is_string($row['registration'] ?? null) ? $row['registration'] : null);
        if ($vehicles === []) return '';
        if ($graphId === '21') $vehicles = array_map(fn(array $parts): array => [$parts[0]], $vehicles);
        $count = count(array_merge(...$vehicles));
        $text = $count . ':' . implode(';', array_map(fn(array $parts): string => implode('/', $parts), $vehicles));
        $country = $row['country'] ?? null;
        if (!in_array((string)($row['mode'] ?? ''), self::NO_COUNTRY_MODES, true) && is_string($country) && $country !== '' && $country !== GraphProjection::UNAVAILABLE) $text .= ', ' . $country;
        return $text;
    }

    /** @return array{vehicles: string, country: ?string} parsed graph 18/21 text; the leading count is recomputed. */
    public static function parseVehicles(string $text): array
    {
        $text = trim($text);
        if ($text === '') return ['vehicles' => '', 'country' => null];
        if (!preg_match('/^(?:\d+\s*:\s*)?([^,]+?)\s*(?:,\s*([A-Za-z]{2}|\d{2}))?$/u', $text, $match)) throw new ApiError('GRAPH_FORMAT', self::VEHICLE_FORMAT, 422);
        $vehicles = self::vehicles($match[1]);
        foreach ($vehicles as $parts) foreach ($parts as $id) if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .\-]*$/u', $id)) throw new ApiError('GRAPH_FORMAT', self::VEHICLE_FORMAT, 422);
        if ($vehicles === []) throw new ApiError('GRAPH_FORMAT', self::VEHICLE_FORMAT, 422);
        return ['vehicles' => implode(';', array_map(fn(array $parts): string => implode('/', $parts), $vehicles)), 'country' => isset($match[2]) && $match[2] !== '' ? strtoupper($match[2]) : null];
    }

    public const VEHICLE_FORMAT = 'Формат: количество:номера, страна — «/» между тягачом и прицепом, «;» между ТС (2:944AKU11/994AQQ11, KZ).';

    /** Example of graphs 18/21 by transport mode. */
    public static function vehicleHint(?string $mode): string
    {
        return match (true) {
            $mode === '40' => '1:KC908, CN — номер рейса, страна регистрации воздушного судна, если указана',
            $mode === '20' => '2:12345678;87654321 — номера вагонов, без страны',
            $mode === '10' => '1:MAERSK KENDAL, DK — название судна и страна',
            default => '2:944AKU11/994AQQ11, KZ — тягач/прицеп, «;» между ТС, страна регистрации',
        };
    }

    private function transportRow(array $draft, ?string $stage): array
    {
        foreach ($draft['transports'] ?? [] as $row) if (($row['stage'] ?? null) === $stage) return $row;
        return [];
    }

    /** Graph 16 as in the print form: the one origin country of graph 34, "РАЗНЫЕ" for several, empty without goods countries. */
    public static function originCountries(array $goods): array
    {
        return array_values(array_unique(array_filter(array_map(fn(array $row): string => (string)($row['originCountry'] ?? ''), $goods), fn(string $code): bool => $code !== '')));
    }

    public static function countryText(?string $code): ?string
    {
        if ($code === null || $code === '') return null;
        $country = (new Classifiers())->country($code);
        return $code . ($country === null ? '' : ' — ' . $country['name']);
    }

    public static function originText(array $goods): ?string
    {
        $summary = self::originSummary($goods);
        if ($summary === null || $summary['code'] === null) return $summary['name'] ?? null;
        return $summary['code'] . ' — ' . $summary['name'];
    }

    /** Values of graph 34 that mean an origin established as unknown. */
    public const UNKNOWN_ORIGINS = ['00', 'НЕИЗВЕСТНО'];

    /**
     * Graph 16 by RULE-16-01 of the production card: computed from graph 34 of every goods item. One country — its short
     * name; several countries, or known and unknown together — «РАЗНЫЕ»; all unknown — «НЕИЗВЕСТНО». While any goods
     * item has no origin yet the graph waits (null).
     * @return ?array{code: ?string, name: string}
     */
    public static function originSummary(array $goods): ?array
    {
        if ($goods === []) return null;
        $codes = [];
        foreach ($goods as $row) {
            $code = trim((string) ($row['originCountry'] ?? ''));
            if ($code === '') return null;
            $codes[in_array($code, self::UNKNOWN_ORIGINS, true) ? 'НЕИЗВЕСТНО' : $code] = true;
        }
        $codes = array_map('strval', array_keys($codes));
        if (count($codes) > 1 || $codes[0] === 'РАЗНЫЕ') return ['code' => null, 'name' => 'РАЗНЫЕ'];
        if ($codes[0] === 'НЕИЗВЕСТНО') return ['code' => null, 'name' => 'НЕИЗВЕСТНО'];
        $country = (new Classifiers())->country($codes[0]);
        return ['code' => $codes[0], 'name' => $country['name'] ?? $codes[0]];
    }

    public static function address(string $graphId, ?string $entityId): string { return 'graph/'.$graphId.'/'.($entityId ?? '_'); }

    /** True when any field of the graph was marked as a conflict between priority documents. */
    private function fieldConflict(array $draft, array $graph, ?string $goodsId): bool
    {
        $registry = new Registry();
        foreach ($graph['fieldBindings'] as $fieldId) {
            $field = $registry->field($fieldId);
            foreach ((new GraphRegistry())->rows($draft, $graph, $field) as $row) {
                if ($field['scope'] === 'goods' && $row['id'] !== $goodsId) continue;
                $address = Draft::address($field['scope'], $field['scope'] === 'declaration' ? null : $row['id'], $field['key']);
                if ($draft['fieldStates'][$address]['conflict'] ?? false) return true;
            }
        }
        return false;
    }

    public function item(array $state, string $graphId, ?string $entityId): array
    {
        foreach ($this->project($state) as $item) if ($item['graphId'] === $graphId && $item['entityId'] === $entityId) return $item;
        throw new ApiError('GRAPH_ENTITY', 'Графа или товар отсутствуют в текущей форме.', 422);
    }

    private function current(array $state): bool { return isset($state['calculation']) && ($state['calculation']['dataRevision'] ?? -1) === ($state['dataRevision'] ?? 0); }

    private function parts(array $row, array $keys): string
    {
        $values = [];
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;
            if (is_array($value)) $value = implode(', ', $value);
            if ($value === null || $value === '' || $value === GraphProjection::UNAVAILABLE) continue;
            $value = is_bool($value) ? ($value ? 'Да' : 'Нет') : (string)$value;
            if (!in_array(mb_strtolower(trim($value)), array_map(fn($s)=>mb_strtolower(trim($s)), $values), true)) $values[] = $value;
        }
        return implode('; ', $values);
    }

    private function compound(array $row, array $keys): string
    {
        return implode('; ', array_map(function($key) use($row) { $v=$row[$key]??'';return is_bool($v)?($v?'Да':'Нет'):(is_array($v)?implode(', ',$v):(string)$v); },$keys));
    }

    private function value(array $draft, array $graph, array $state, ?array $goods): ?string
    {
        $d = $draft['declaration']; $id = $graph['id'];
        if ($graph['fillMode'] === 'not_applicable') return 'Не заполняется';
        if (in_array($id, ['2','8','9','14'], true)) {
            $rows = (new GraphRegistry())->rows($draft, $graph, (new Registry())->field('party.name'));
            foreach ($rows as $row) {
                $text = $this->parts($row, ['name','briefName','country','region','city','street','postalCode','taxId','identifierKind']);
                if ($text !== '') return $text;
            }
            return null;
        }
        if (in_array($id, ['18','21'], true)) {
            foreach ($draft['transports'] as $row) if ($row['stage'] === $graph['entityRole']) return self::vehicleText($row, $id) ?: null;
        }
        if ($graph['calculationStage'] === 'result') {
            if (!$this->current($state)) return null;
            if ($id === '12') return $state['calculation']['totals']['customsValue'] ?? null;
            foreach ($state['calculation']['items'] as $item) if ($item['id'] === ($goods['id'] ?? null)) {
                if ($id === '45') return $item['customsValue'];
                if ($id === '46') return $item['statisticalValue'];
                if ($id === '47') return '1010: '.$item['fee'].'; 2010: '.$item['duty'].'; 5060: '.$item['vat'];
            }
        }
        return match ($id) {
            '1' => $this->parts($d, ['kind','procedure','format']),
            '5' => (string)count($draft['goods']),
            '6' => isset($d['packageCount']) ? (string)$d['packageCount'] : null,
            '11' => $d['tradeCountry'], '15' => $d['dispatchCountry'], '16' => self::originText($draft['goods']), '17' => self::countryText($d['destinationCountry'] ?? null),
            '19' => Graph31::containerFlag($draft),
            '20' => trim(($d['deliveryCode'] ?? '').' '.($d['deliveryPlace'] ?? '')) ?: null,
            '22' => $this->parts($d, ['invoiceCurrency','invoiceTotal']),
            '23' => $d['invoiceCurrency'] === 'KZT' ? '1 KZT = 1 KZT' : null,
            // Graph 24 (DT-24 §8): the nature of the deal and its feature after a space, e.g. «010 00».
            '24' => trim((string)($d['transactionCode'] ?? '').' '.(string)($d['transactionFeature'] ?? '')) ?: null,
            '29' => $this->parts($d, ['borderOfficeCode','borderOfficeCountry','borderOfficeName']) ?: null,
            '30' => self::locationText($d),
            '31' => $goods === null ? null : (Graph31::text($draft, $goods) ?: null),
            '32' => isset($goods['ordinal']) ? (string)$goods['ordinal'] : null,
            '35' => $goods === null ? null : self::massText($goods),
            '36' => self::preferenceText($goods ?? []),
            '39' => $goods === null ? null : self::quotaText($goods),
            // Graph 40 (DT-40 §8): «registration number/item» of each previous document, separated by «; ».
            '40' => $goods === null ? null : (implode('; ', array_values(array_filter((array) ($goods['previousDocuments'] ?? []), fn($entry) => is_string($entry) && trim($entry) !== ''))) ?: null),
            // Graph 37 (DT-37 §8): «current+previous» and the movement feature after a space, e.g. «4000 000».
            '37' => trim((string)($d['procedure'] ?? '').(string)($goods['previousProcedure'] ?? '').' '.(string)($goods['movementFeature'] ?? '')) ?: null,
            '43' => '1',
            // Graph 48 (DT-B-48 §2): «kind-date» of each deadline of the deferral or instalment.
            '48' => ($d['deferment'] ?? null) === true ? (implode('; ', array_map(fn($date) => trim((string)($d['deferredPaymentCode'] ?? '')).'-'.(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', (string)$date, $m) ? $m[3].'.'.$m[2].'.'.$m[1] : (string)$date), array_values(array_filter((array)($d['deferredDeadlines'] ?? []), fn($date) => is_string($date) && $date !== '')))) ?: null) : null,
            '44' => GraphCodecs::documentText($draft['documents'],$goods['id'] ?? null),
            '54' => $this->parts($d, ['signatoryPlace','signatoryLastName','signatoryFirstName','signatoryMiddleName','signatoryPosition','signatoryContact','representativeRegistry','representativeContractNumber','representativeContractDate','authorityNumber','authorityDate','authorityValidUntil']) ?: null,
            default => null,
        };
    }

    private function evidence(array $draft, array $graph, ?string $goodsId): array
    {
        $ids = []; $registry = new Registry(); $graphs = new GraphRegistry();
        foreach ($graph['fieldBindings'] as $fieldId) {
            $field = $registry->field($fieldId);
            foreach ($graphs->rows($draft, $graph, $field) as $row) {
                if ($field['scope'] === 'goods' && $row['id'] !== $goodsId) continue;
                $address = Draft::address($field['scope'], $field['scope'] === 'declaration' ? null : $row['id'], $field['key']);
                array_push($ids, ...($draft['fieldStates'][$address]['evidenceIds'] ?? []));
            }
        }
        return array_values(array_unique($ids));
    }

    /** "profile" or "transport_document" when the graph text comes only from GraphDefaults, for the "По умолчанию" label. */
    private function origin(array $draft, array $graph, ?string $goodsId): ?string
    {
        $registry = new Registry(); $graphs = new GraphRegistry(); $origins = [];
        foreach ($graph['fieldBindings'] as $fieldId) {
            $field = $registry->field($fieldId);
            foreach ($graphs->rows($draft, $graph, $field) as $row) {
                if ($field['scope'] === 'goods' && $row['id'] !== $goodsId) continue;
                if (Conditions::missing($row[$field['key']] ?? null)) continue;
                $meta = $draft['fieldStates'][Draft::address($field['scope'], $field['scope'] === 'declaration' ? null : $row['id'], $field['key'])] ?? [];
                $origins[] = ($meta['rule'] ?? null) === 'transport_document' ? 'transport_document' : (($meta['status'] ?? null) === 'profile' ? 'profile' : 'other');
            }
        }
        if ($origins === [] || in_array('other', $origins, true)) return null;
        return in_array('transport_document', $origins, true) ? 'transport_document' : 'profile';
    }

    /**
     * Party graphs 2, 8, 9, 14 (VAL-02-02, 08-02, 09-02, 14-02): two documents give different values of the same
     * sub-field after normalization (case, spaces, punctuation). A sub-field missing in one document is not a conflict.
     */
    public function sourceConflict(array $state, array $graph, ?string $goodsId = null): bool
    {
        [, $all] = $this->documentParts($state, $graph, $goodsId);
        return array_filter($all, fn($values) => count($values) > 1) !== [];
    }

    private function choices(array $state, array $graph, ?string $goodsId): array
    {
        [$documents, $all, $order] = $this->documentParts($state, $graph, $goodsId);
        if ($documents === []) return [];
        // Compatible partial documents combine; a disagreement keeps whole source proposals.
        if (array_filter($all, fn($values)=>count($values)>1) === []) {
            $documents = ['merged'=>['parts'=>$all,'evidenceIds'=>array_merge(...array_column($documents,'evidenceIds')),'rank'=>min(array_column($documents,'rank'))]];
        }
        return $this->documentChoicesText($state, $graph, $goodsId, $documents, $order);
    }

    /** Candidate values of the graph fields per source document and per sub-field, keyed by the normalized value. */
    private function documentParts(array $state, array $graph, ?string $goodsId): array
    {
        $registry = new Registry(); $graphs = new GraphRegistry(); $addresses = []; $order = [];
        foreach ($graph['fieldBindings'] as $fieldId) {
            $field = $registry->field($fieldId);
            if (in_array($field['key'], ['sameAsRole','signatureDate','groupConfirmed','containerNumbers'], true)) continue;
            $order[] = $field['key'];
            foreach ($graphs->rows($state['draft'], $graph, $field) as $row) {
                if ($field['scope'] === 'goods' && $row['id'] !== $goodsId) continue;
                $addresses[Draft::address($field['scope'], $field['scope'] === 'declaration' ? null : $row['id'], $field['key'])] = $field['key'];
            }
        }
        $documents = []; $all = [];
        foreach ($state['candidates'] ?? [] as $candidate) {
            $key = $addresses[$candidate['address']] ?? null;
            if ($key === null || !$candidate['valid']) continue;
            foreach ($candidate['evidenceIds'] as $evidenceId) {
                $source = $state['evidence'][$evidenceId] ?? null;
                if ($source === null) continue;
                $document = $source['documentId']; $value = $candidate['value']; $signature = \Customs\FieldMapping\DraftFiller::valueKey($value);
                $documents[$document]['parts'][$key][$signature] = $value;
                $documents[$document]['evidenceIds'][] = $evidenceId;
                $documents[$document]['rank']=min($documents[$document]['rank']??99,$candidate['rank']??99);
                $all[$key][$signature] = $value;
            }
        }
        return [$documents, $all, $order];
    }

    private function documentChoicesText(array $state, array $graph, ?string $goodsId, array $documents, array $order): array
    {
        $choices = [];
        foreach ($documents as $document) {
            if (array_filter($document['parts'], fn($values)=>count($values)>1) !== []) continue;
            $parts = array_map(fn($values)=>array_values($values)[0], $document['parts']);
            $text = in_array($graph['id'],['18','21'],true) ? self::vehicleText([...$this->transportRow($state['draft'], $graph['entityRole']), ...$parts], $graph['id']) : (in_array($graph['id'],['20','24','36','37'],true) ? $this->compound($parts,$order) : $this->parts($parts, $order));
            if ($text === '') continue;
            $id = 'graph-'.hash('sha256', json_encode([$graph['id'],$goodsId,\Customs\FieldMapping\DraftFiller::valueKey($text)], JSON_UNESCAPED_UNICODE));
            $evidence = array_values(array_unique($document['evidenceIds']));
            if (isset($choices[$id])) $evidence = array_values(array_unique([...$choices[$id]['evidenceIds'], ...$evidence]));
            $choices[$id] = ['id'=>$id,'value'=>$text,'evidenceIds'=>$evidence,'rank'=>$document['rank']??99];
        }
        $choices=array_values($choices);usort($choices,fn($a,$b)=>$a['rank']<=>$b['rank']);return $choices;
    }

    private function documentChoices(array $state, ?string $goodsId): array
    {
        $choices=[];
        foreach($state['draft']['documents'] as $record) {
            if(($record['goodsIds']??[])!==[]&&!in_array($goodsId,$record['goodsIds'],true))continue;
            $conflict=false;
            foreach(['kind','number','date','presentationCode','validFrom','validUntil'] as $key){$m=$state['draft']['fieldStates']['document/'.$record['id'].'/'.$key]??[];if(($m['conflict']??false)||($m['needsReview']??false))$conflict=true;}
            if(!$conflict)continue;$bySource=[];
            foreach($state['candidates']??[] as $candidate) {
                if(($candidate['entityId']??null)!==$record['id']||!$candidate['valid']||!str_starts_with($candidate['fieldId'],'document.'))continue;
                $key=substr($candidate['fieldId'],9);if(!in_array($key,['kind','number','date','name','presentationCode','validFrom','validUntil'],true))continue;
                foreach($candidate['evidenceIds'] as $proof)if(isset($state['evidence'][$proof])){$doc=$state['evidence'][$proof]['documentId'];$bySource[$doc]['values'][$key][json_encode($candidate['value'])]=$candidate['value'];$bySource[$doc]['proof'][]=$proof;}
            }
            foreach($bySource as $source) {
                if(array_filter($source['values'],fn($v)=>count($v)>1)!==[])continue;
                $values=array_map(fn($v)=>array_values($v)[0],$source['values']);$copy=$state['draft']['documents'];
                foreach($copy as &$row)if($row['id']===$record['id'])$row=array_replace($row,$values);unset($row);
                $id='document-choice-'.hash('sha256',json_encode([$record['id'],$values],JSON_UNESCAPED_UNICODE));
                $changed=array_replace($record,$values);$proof=array_values(array_unique([...($choices[$id]['evidenceIds']??[]),...$source['proof']]));
                $choices[$id]=['id'=>$id,'recordId'=>$record['id'],'recordValues'=>$values,'value'=>GraphCodecs::documentText($copy,$goodsId),'label'=>($changed['kind']??'').' №'.($changed['number']??'—').' · '.($changed['date']??'—').' · '.($changed['presentationCode']??'—'),'evidenceIds'=>$proof];
            }
        }
        return array_values($choices);
    }

    private function legacyManual(array $draft,array $graph,?string $goodsId):array
    {
        $manual=false;$conflict=false;$registry=new Registry();$graphs=new GraphRegistry();
        foreach($graph['fieldBindings'] as $fieldId) {
            $f=$registry->field($fieldId);if(in_array($f['key'],['sameAsRole','groupConfirmed'],true))continue;
            foreach($graphs->rows($draft,$graph,$f) as $row) {
                if($f['scope']==='goods'&&$row['id']!==$goodsId)continue;
                $m=$draft['fieldStates'][Draft::address($f['scope'],$f['scope']==='declaration'?null:$row['id'],$f['key'])]??[];
                if(in_array($m['status']??'',['manual','selected'],true))$manual=true;
                if(($m['needsReview']??false)||($m['conflict']??false))$conflict=true;
            }
        }
        return [$manual,$conflict];
    }
}
