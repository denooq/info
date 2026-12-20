<?php
declare(strict_types=1);
namespace Customs\Domain;

use Brick\Math\BigDecimal;

/**
 * Graph 31 of DT40 as three blocks — description, packaging, containers — and the containers of graph 19.
 * The AI fills plain fields (package name as in the document, container numbers and sizes as text);
 * the rows of the packaging and container tables are built here once and then belong to the user.
 */
final class Graph31
{
    public const NO_CONTAINER = 'товар перевозится без контейнера либо сведения отсутствуют';
    public const IN_CONTAINER = 'товар перевозится в контейнере';
    public const UNKNOWN_CODE = '00';
    public const ABSENT = 'ОТСУТСТВУЕТ';
    /** Air transport: the container size is not declared. */
    public const AIR_MODE = '40';
    public const PACKAGE_KINDS = ['package', 'pallet', 'tara'];
    /** The «Без упаковки» choice of the packaging kind list. */
    public const NO_PACKAGE = 'none';

    public static function seedContainers(array &$draft): void
    {
        $draft['containers'] = array_values($draft['containers'] ?? []);
        $declaration = $draft['declaration'];
        $known = array_map(fn(array $row): string => (string) ($row['number'] ?? ''), $draft['containers']);
        $specs = array_values(array_filter((array) ($declaration['containerSizes'] ?? []), 'is_string'));
        // A bare «0»/«1» is the graph 19 flag read as a number, not a container.
        $numbers = array_values(array_filter((array) ($declaration['containerNumbers'] ?? []), fn($n): bool => is_string($n) && mb_strlen(trim($n)) >= 4));
        foreach ($numbers as $number) {
            if (in_array($number, $known, true)) continue;
            $spec = null;
            foreach ($specs as $text) if (str_contains(self::compact($text), self::compact($number))) $spec = $text;
            if ($spec === null && count($specs) === 1 && count($numbers) === 1) $spec = $specs[0];
            [$length, $size, $type] = self::containerCodes((string) $spec);
            $id = 'container-' . substr(hash('sha256', $number), 0, 16);
            $draft['containers'][] = ['id' => $id, 'number' => $number, 'lengthCode' => $length, 'sizeCode' => $size, 'typeCode' => $type];
            $evidence = $draft['fieldStates']['declaration/_/containerNumbers']['evidenceIds'] ?? [];
            $draft['fieldStates'][Draft::address('container', $id, 'number')] = [...DeclarationDate::meta('auto'), 'evidenceIds' => $evidence];
            foreach (['lengthCode' => $length, 'sizeCode' => $size, 'typeCode' => $type] as $key => $code)
                $draft['fieldStates'][Draft::address('container', $id, $key)] = DeclarationDate::meta($code === self::UNKNOWN_CODE ? 'profile' : 'rule');
            $known[] = $number;
        }
        $air = false;
        foreach ($draft['transports'] ?? [] as $transport) if (($transport['stage'] ?? null) === 'border' && ($transport['mode'] ?? null) === self::AIR_MODE) $air = true;
        if ($air) foreach ($draft['containers'] as &$row) { $row['lengthCode'] = self::UNKNOWN_CODE; $row['sizeCode'] = self::UNKNOWN_CODE; }
        unset($row);
        $list = [];
        foreach ($draft['containers'] as $row) if (is_string($row['number'] ?? null) && trim($row['number']) !== '' && !in_array($row['number'], $list, true)) $list[] = $row['number'];
        $draft['declaration']['containerNumbers'] = $list;
        // The flag read as a container number leaves the goods items too; a real unknown number stays for the check.
        foreach ($draft['goods'] as &$goods) if (isset($goods['containerNumbers']) && is_array($goods['containerNumbers']))
            $goods['containerNumbers'] = array_values(array_filter($goods['containerNumbers'], fn($n): bool => is_string($n) && (mb_strlen(trim($n)) >= 4 || in_array($n, $list, true))));
        unset($goods);
    }

    /** Package rows of a goods item from the names of its documents (once per item; afterwards the rows are the user's). */
    public static function seedPackages(array &$draft): void
    {
        $draft['packages'] = array_values($draft['packages'] ?? []);
        $ids = array_column($draft['goods'], 'id');
        $draft['packages'] = array_values(array_filter($draft['packages'], fn(array $row): bool => in_array($row['goodsId'] ?? null, $ids, true)));
        foreach ($draft['goods'] as &$goods) {
            if ($goods['_packagesSeeded'] ?? false) continue;
            $sources = [['package', $goods['packageKind'] ?? null, $goods['packageQuantity'] ?? null, 'packageKind'], ['pallet', $goods['palletKind'] ?? null, $goods['palletQuantity'] ?? null, 'palletKind']];
            if (array_filter($sources, fn(array $s): bool => is_string($s[1]) && trim($s[1]) !== '') === []) continue;
            foreach ($sources as [$kind, $name, $quantity, $key]) {
                if (!is_string($name) || trim($name) === '') continue;
                $id = 'package-' . substr(hash('sha256', $goods['id'] . '|' . $kind . '|' . $name), 0, 16);
                $code = self::packageCode($name, $kind);
                $draft['packages'][] = ['id' => $id, 'goodsId' => $goods['id'], 'kind' => $kind, 'code' => $code, 'quantity' => is_int($quantity) ? $quantity : null, 'sourceName' => trim($name)];
                $evidence = $draft['fieldStates'][Draft::address('goods', $goods['id'], $key)]['evidenceIds'] ?? [];
                $draft['fieldStates'][Draft::address('package', $id, 'code')] = $code === null ? [...DeclarationDate::meta('unknown'), 'evidenceIds' => $evidence, 'needsReview' => true] : [...DeclarationDate::meta('auto'), 'evidenceIds' => $evidence];
                $draft['fieldStates'][Draft::address('package', $id, 'quantity')] = DeclarationDate::meta(is_int($quantity) ? 'linked' : 'unknown');
                $draft['fieldStates'][Draft::address('package', $id, 'sourceName')] = [...DeclarationDate::meta('auto'), 'evidenceIds' => $evidence];
            }
            $goods['_packagesSeeded'] = true;
        }
        unset($goods);
    }

    /**
     * The ticked packaging kinds of each goods item (block 2): the kinds of its package rows, or «Без упаковки»
     * (noPackage) when the documents gave none. Set once per item; afterwards the choice is the user's.
     */
    public static function seedKinds(array &$draft): void
    {
        foreach ($draft['goods'] as &$goods) {
            $address = Draft::address('goods', $goods['id'], 'packageKinds');
            if (isset($draft['fieldStates'][$address])) continue;
            $kinds = array_values(array_intersect(self::PACKAGE_KINDS, array_column(self::packages($draft, $goods['id']), 'kind')));
            $goods['packageKinds'] = $kinds;
            $goods['noPackage'] = $kinds === [];
            $draft['fieldStates'][$address] = DeclarationDate::meta($kinds === [] ? 'profile' : 'rule');
            $draft['fieldStates'][Draft::address('goods', $goods['id'], 'noPackage')] = DeclarationDate::meta($kinds === [] ? 'profile' : 'rule');
        }
        unset($goods);
    }

    /**
     * A new choice of packaging kinds: «none» alone is «Без упаковки» and drops all rows of the item;
     * otherwise the rows of the unticked kinds go.
     * @return list<string> the kinds to store
     */
    public static function chooseKinds(array &$draft, string $goodsId, array $choice): array
    {
        $none = in_array(self::NO_PACKAGE, $choice, true);
        if ($none && count($choice) > 1) throw new \Customs\Http\ApiError('FIELD_VALUE', '«Без упаковки» не сочетается с другими видами.', 422);
        if (array_diff($choice, [...self::PACKAGE_KINDS, self::NO_PACKAGE]) !== []) throw new \Customs\Http\ApiError('FIELD_VALUE', 'Неизвестный вид упаковки.', 422);
        $kinds = $none ? [] : array_values(array_intersect(self::PACKAGE_KINDS, $choice));
        $removed = [];
        $draft['packages'] = array_values(array_filter($draft['packages'] ?? [], function (array $row) use ($goodsId, $kinds, &$removed): bool {
            $keep = ($row['goodsId'] ?? null) !== $goodsId || in_array($row['kind'] ?? null, $kinds, true);
            if (!$keep) $removed[] = $row['id'];
            return $keep;
        }));
        foreach (array_keys($draft['fieldStates'] ?? []) as $key) foreach ($removed as $id) if (str_starts_with($key, 'package/' . $id . '/')) unset($draft['fieldStates'][$key]);
        foreach ($draft['goods'] as &$goods) if ($goods['id'] === $goodsId) $goods['noPackage'] = $none;
        unset($goods);
        $draft['fieldStates'][Draft::address('goods', $goodsId, 'noPackage')] = DeclarationDate::meta('manual');
        return $kinds;
    }

    /** Container load of each goods item («номер:1» whole container, «номер:2» part); kept as the user set it. */
    public static function loads(array &$draft): void
    {
        $holders = [];
        foreach ($draft['goods'] as $goods) foreach ((array) ($goods['containerNumbers'] ?? []) as $number) $holders[$number][] = $goods['id'];
        foreach ($draft['goods'] as &$goods) {
            $numbers = array_values((array) ($goods['containerNumbers'] ?? []));
            $manual = in_array($draft['fieldStates'][Draft::address('goods', $goods['id'], 'containerLoads')]['status'] ?? null, ['manual', 'selected'], true);
            $current = self::loadMap((array) ($goods['containerLoads'] ?? []));
            $loads = [];
            foreach ($numbers as $number) $loads[] = $number . ':' . ($manual && isset($current[$number]) ? $current[$number] : (count($holders[$number] ?? []) > 1 ? '2' : '1'));
            if ($loads !== array_values((array) ($goods['containerLoads'] ?? []))) {
                $goods['containerLoads'] = $loads;
                if (!$manual) $draft['fieldStates'][Draft::address('goods', $goods['id'], 'containerLoads')] = DeclarationDate::meta('rule');
            }
        }
        unset($goods);
    }

    /**
     * After a container row was removed or renumbered: graph 19 lists only the numbers of the rows, and the goods
     * items and their loads follow (a renamed container keeps its links).
     */
    public static function syncContainers(array &$draft, ?string $from = null, ?string $to = null): void
    {
        $list = [];
        foreach ($draft['containers'] ?? [] as $row) if (is_string($row['number'] ?? null) && trim($row['number']) !== '' && !in_array($row['number'], $list, true)) $list[] = $row['number'];
        $draft['declaration']['containerNumbers'] = $list;
        foreach ($draft['goods'] as &$goods) {
            $rename = fn(array $values): array => array_values(array_unique(array_map(fn($n) => $from !== null && $n === $from ? $to : $n, $values)));
            $goods['containerNumbers'] = array_values(array_filter($rename((array) ($goods['containerNumbers'] ?? [])), fn($n): bool => in_array($n, $list, true)));
            $loads = [];
            foreach (self::loadMap((array) ($goods['containerLoads'] ?? [])) as $number => $load) {
                $number = $from !== null && (string) $number === $from ? $to : (string) $number;
                if (in_array($number, $goods['containerNumbers'], true)) $loads[] = $number . ':' . $load;
            }
            $goods['containerLoads'] = $loads;
        }
        unset($goods);
    }

    public static function removeContainer(array &$draft): void { self::syncContainers($draft); }

    /** @return array<string,string> container number => load code */
    public static function loadMap(array $loads): array
    {
        $map = [];
        foreach ($loads as $entry) if (is_string($entry) && preg_match('/^(.+):([12])$/u', $entry, $m)) $map[$m[1]] = $m[2];
        return $map;
    }

    private static function compact(string $text): string { return mb_strtoupper(preg_replace('/[\s\-]+/u', '', $text) ?? $text); }

    /**
     * Length, width/height and type codes (decision 378, appendices 30-32) from a document text:
     * an ISO size-type code ("45G1", "22G1") or a size with a type ("40'HC", "20 GP"); "00" for anything unknown.
     * @return array{0:string,1:string,2:string}
     */
    public static function containerCodes(string $text): array
    {
        $lists = Registry::resource('catalogs')['lists'];
        $has = fn(string $list, string $code): bool => in_array($code, array_column($lists[$list], 'code'), true);
        $text = mb_strtoupper($text);
        // A size in feet with a foot mark or a kind: «40'HC», «1x20 GP», «45 FT».
        if (preg_match('/(?<!\d)(20|40|45)\s*(\'|’|FT\b|FEET|ФУТ)?\s*(HC|HQ|HIGH\s*CUBE|GP|DV|DC|ST|RF|RH|OT|FR|TK)?(?![A-Z0-9])/u', $text, $m) && (($m[2] ?? '') !== '' || ($m[3] ?? '') !== '')) {
            $kind = preg_replace('/\s+/u', '', $m[3] ?? '');
            $type = match ($kind) { 'GP', 'DV', 'DC', 'ST', 'HC', 'HQ', 'HIGHCUBE' => 'GP', 'RF', 'RH' => 'R1', 'OT' => 'UT', 'FR' => 'P1', 'TK' => 'TN', default => self::UNKNOWN_CODE };
            return [['20' => '2', '40' => '4', '45' => 'L'][$m[1]], in_array($kind, ['HC', 'HQ', 'HIGHCUBE'], true) || $m[1] === '45' ? '5' : '2', $has('containerTypes', $type) ? $type : self::UNKNOWN_CODE];
        }
        // An ISO 6346 size-type code: «45G1», «22G1».
        if (preg_match_all('/(?<![A-Z0-9])([1-4A-HKLMNPX])([0-9C-FL-NPX])([A-Z][0-9])(?![A-Z0-9])/u', $text, $all, PREG_SET_ORDER))
            foreach ($all as $m) if ($has('containerLengths', $m[1]) && $has('containerSizes', $m[2]) && $has('containerTypes', $m[3])) return [$m[1], $m[2], $m[3]];
        return [self::UNKNOWN_CODE, self::UNKNOWN_CODE, self::UNKNOWN_CODE];
    }

    private const PACKAGE_SYNONYMS = [
        'CT' => ['carton', 'carton box', 'cartons', 'ctn', 'ctns', 'carton case', 'paper carton', 'картонная коробка', 'коробка картонная', 'гофрокоробка', 'картон'],
        'BX' => ['box', 'boxes', 'коробка', 'коробки'],
        'PX' => ['pallet', 'pallets', 'plt', 'plts', 'skid', 'поддон', 'поддоны', 'паллет', 'паллета', 'палета'],
        '8A' => ['wooden pallet', 'wood pallet', 'деревянный поддон', 'поддон деревянный'],
        'BG' => ['bag', 'bags', 'мешок', 'мешки'],
        'SA' => ['sack', 'sacks', 'куль'],
        'CS' => ['case', 'cases', 'wooden case', 'ящик', 'ящики'],
        'CR' => ['crate', 'crates', 'обрешетка', 'обрешётка'],
        'DR' => ['drum', 'drums', 'барабан'],
        'BA' => ['barrel', 'barrels'],
        'CK' => ['cask', 'casks', 'бочка', 'бочки'],
        'RO' => ['roll', 'rolls', 'рулон', 'рулоны'],
        'BE' => ['bundle', 'bundles', 'связка', 'пачка'],
        'PK' => ['package', 'packages', 'pkg', 'pkgs', 'упаковка', 'место', 'места'],
        'CL' => ['coil', 'coils', 'бухта'],
        'NE' => ['unpacked', 'без упаковки', 'не упакован'],
    ];

    /** Code of the packaging catalog (decision 378, appendix 12) for a name as written in a document; null when it is not recognised. */
    public static function packageCode(?string $name, string $kind = 'package'): ?string
    {
        if (!is_string($name) || trim($name) === '') return null;
        $rows = Registry::resource('catalogs')['lists']['packages'];
        $codes = array_column($rows, 'code');
        $raw = trim($name);
        if (in_array(mb_strtoupper($raw), $codes, true)) return mb_strtoupper($raw);
        $norm = self::normalizeName($raw);
        foreach ($rows as $row) if ($norm === self::normalizeName((string) ($row['nameEn'] ?? '')) || $norm === self::normalizeName((string) $row['label'])) return $row['code'];
        $best = null; $bestLength = 0;
        foreach (self::PACKAGE_SYNONYMS as $code => $words) foreach ($words as $word) {
            $word = self::normalizeName($word);
            if (($norm === $word || preg_match('/(^| )' . preg_quote($word, '/') . '( |$)/u', $norm)) && mb_strlen($word) > $bestLength && in_array($code, $codes, true)) { $best = $code; $bestLength = mb_strlen($word); }
        }
        if ($best === null && $kind === 'pallet') return in_array('PX', $codes, true) ? 'PX' : null;
        return $best;
    }

    private static function normalizeName(string $name): string
    {
        $name = mb_strtolower($name);
        $name = str_replace(['cartoon', 'ё'], ['carton', 'е'], $name);
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;
        $name = preg_replace('/^(a|an|the)\s+/u', '', trim($name)) ?? $name;
        return trim($name);
    }

    /** Graph 19 follows the answer «Как товар пересекал границу?»; without an answer, 1 with containers, otherwise 0. */
    public static function containerFlag(array $draft): string
    {
        $fact = Facts::value($draft, 'container');
        if ($fact === 'yes') return '1';
        if ($fact === 'no') return '0';
        return ($draft['declaration']['containerNumbers'] ?? []) === [] ? '0' : '1';
    }

    public static function containerFlagText(array $draft): string
    {
        return self::containerFlag($draft) === '1' ? '1 — ' . self::IN_CONTAINER : '0 — ' . self::NO_CONTAINER;
    }

    /** Block 1: name and description with the required statements in Russian capitals. */
    public static function descriptionText(array $goods): string
    {
        $text = static fn($value): string => is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? $value) : (is_int($value) || is_float($value) ? (string) $value : '');
        $name = $text($goods['description'] ?? null);
        if ($name === '') return '';
        if (($purpose = $text($goods['purpose'] ?? null)) !== '') $name .= ' (' . $purpose . ')';
        $parts = [$name];
        foreach (['tradeMark' => 'ТОВАРНЫЙ ЗНАК', 'brand' => 'МАРКА', 'model' => 'МОДЕЛЬ', 'article' => 'АРТИКУЛ'] as $key => $label) $parts[] = $label . ' ' . (($value = $text($goods[$key] ?? null)) !== '' ? $value : self::ABSENT);
        foreach (['manufacturer' => 'ПРОИЗВОДИТЕЛЬ', 'grade' => 'СОРТ', 'standard' => 'СТАНДАРТ', 'material' => 'МАТЕРИАЛ', 'composition' => 'СОСТАВ', 'characteristics' => ''] as $key => $label)
            if (($value = $text($goods[$key] ?? null)) !== '') $parts[] = trim($label . ' ' . $value);
        if (($quantity = self::quantityText($goods)) !== '') $parts[] = 'КОЛИЧЕСТВО ' . $quantity;
        if (($date = $text($goods['productionDate'] ?? null)) !== '') $parts[] = 'ДАТА ИЗГОТОВЛЕНИЯ ' . $date;
        return mb_strtoupper(implode(' ', $parts));
    }

    /** Quantity of the description: its own field, else graph 41, else the net mass in kilograms. */
    public static function quantityText(array $goods): string
    {
        $number = static function ($value): ?string {
            if ($value === null || $value === '') return null;
            try { $text = (string) BigDecimal::of((string) $value); } catch (\Throwable) { return null; }
            return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
        };
        if (($q = $number($goods['descriptionQuantity'] ?? null)) !== null) return trim($q . ' ' . (string) ($goods['descriptionUnit'] ?? ''));
        if (($q = $number($goods['additionalQuantity'] ?? null)) !== null && is_string($goods['additionalUnit'] ?? null) && $goods['additionalUnit'] !== '')
            return $q . ' ' . rtrim(CompactGraphs::unitSymbol($goods['additionalUnit']), '.');
        if (($q = $number($goods['netMass'] ?? null)) !== null) return $q . ' КГ';
        return '';
    }

    /** Package rows of a goods item by kind. */
    public static function packages(array $draft, string $goodsId, ?string $kind = null): array
    {
        return array_values(array_filter($draft['packages'] ?? [], fn(array $row): bool => ($row['goodsId'] ?? null) === $goodsId && ($kind === null || ($row['kind'] ?? null) === $kind)));
    }

    /**
     * Block 2 (Решение № 257, DT-Goods): places, packages «код-количество», pallets «количество/код»
     * («3 CT-3, 1/PX», «1 БЕЗ УПАКОВКИ»). Partly filled places are not entered; consumer packaging is block 2.1.
     */
    public static function packagingText(array $draft, array $goods): string
    {
        $places = $goods['packageQuantity'] ?? null;
        $head = is_int($places) ? (string) $places : '';
        if ($goods['noPackage'] ?? false) return trim($head . ' БЕЗ УПАКОВКИ');
        $rows = [];
        foreach (self::packages($draft, $goods['id'], 'package') as $row) $rows[] = ($row['code'] ?? '?') . (is_int($row['quantity'] ?? null) ? '-' . $row['quantity'] : '');
        foreach (self::packages($draft, $goods['id'], 'pallet') as $row) $rows[] = (is_int($row['quantity'] ?? null) ? $row['quantity'] . '/' : '') . ($row['code'] ?? '?');
        return trim($head . ' ' . implode(', ', $rows));
    }

    /** Block 2.1: codes of the consumer or individual packaging, comma-separated without spaces («BX,PU»). */
    public static function taraText(array $draft, array $goods): string
    {
        if ($goods['noPackage'] ?? false) return '';
        $codes = array_values(array_unique(array_filter(array_map(fn(array $row) => $row['code'] ?? null, self::packages($draft, $goods['id'], 'tara')))));
        return implode(',', $codes);
    }

    /** Block 3: containers of the goods item with the load, or the graph 19 = 0 statement. */
    public static function containerText(array $draft, array $goods): string
    {
        if (self::containerFlag($draft) === '0') return self::NO_CONTAINER;
        $loads = self::loadMap((array) ($goods['containerLoads'] ?? []));
        $numbers = array_values((array) ($goods['containerNumbers'] ?? []));
        return $numbers === [] ? '' : implode(', ', array_map(fn(string $n): string => $n . '/' . ($loads[$n] ?? '1'), $numbers));
    }

    /** The whole graph 31 text: «1. описание 2. места и упаковка 2.1. тара 3. контейнеры» (3 only when graph 19 = 1). */
    /**
     * Subfields 31.4 (excise stamps), 31.13 (marking codes) and 31.15 (traceability quantity and unit), each only when
     * its goods question is answered «Да» (DT-31 §2, DT-Goods «Остальные части»). @return array<string,string>
     */
    public static function marks(array $goods): array
    {
        $text = static fn($value): string => is_string($value) || is_int($value) || is_float($value) ? trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '') : '';
        $result = [];
        if (($goods['hasExciseStamps'] ?? false) === true && $text($goods['exciseStamps'] ?? null) !== '') $result['4'] = $text($goods['exciseStamps']);
        if (($goods['hasMarking'] ?? false) === true && $text($goods['markingCodes'] ?? null) !== '') $result['13'] = $text($goods['markingCodes']);
        if (($goods['isTraceable'] ?? false) === true && $text($goods['traceQuantity'] ?? null) !== '') $result['15'] = trim($text($goods['traceQuantity']) . ' ' . $text($goods['traceUnit'] ?? null));
        return $result;
    }

    public static function marksText(array $goods): string
    {
        $parts = [];
        foreach (self::marks($goods) as $number => $text) $parts[] = $number . '. ' . $text;
        return implode(' ', $parts);
    }

    public static function text(array $draft, array $goods): string
    {
        $blocks = ['1' => self::descriptionText($goods), '2' => self::packagingText($draft, $goods), '2.1' => self::taraText($draft, $goods)];
        if (self::containerFlag($draft) === '1') $blocks['3'] = self::containerText($draft, $goods);
        foreach (self::marks($goods) as $number => $text) $blocks[$number] = $text;
        $parts = [];
        foreach ($blocks as $number => $text) if ($text !== '') $parts[] = $number . '. ' . $text;
        return implode(' ', $parts);
    }
}
