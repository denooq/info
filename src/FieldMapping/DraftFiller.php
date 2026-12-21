<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Brick\Math\BigDecimal;
use Customs\Domain\Conditions;
use Customs\Domain\Draft;
use Customs\Domain\MassNormalizer;
use Customs\Domain\Normalizer;
use Customs\Domain\Registry;
use Customs\Http\ApiError;

/**
 * Writes mapping.json into the session draft in the shape the second page already reads:
 * values, candidates (all variants with their checks), evidence (document + page + quote) and fieldStates.
 * Non-empty values the user typed or chose (status manual/selected) are never overwritten.
 */
final class DraftFiller
{
    public const PREFIX = 'fm-';
    private const USER_STATUSES = ['manual', 'selected'];
    /** Calculated declaration fields are derived by GraphDefaults from these inputs. */
    private const CALCULATED_INPUTS = [];

    private Registry $registry;
    private Draft $draft;
    private Normalizer $normalizer;

    public function __construct()
    {
        $this->registry = new Registry();
        $this->draft = new Draft($this->registry);
        $this->normalizer = new Normalizer();
    }

    public function fill(array $state, array $mapping): array
    {
        if (($mapping['status'] ?? null) !== 'completed') return $state;
        // Evidence points at the uploaded file (preview, deletion); the source label names the file and page range.
        $documentIds = [];
        foreach ($mapping['documentRecords'] ?? [] as $record) $documentIds[QuoteVerifier::normalize($record['fileName'])] = $record['fileId'] ?? $record['documentId'];

        $state = $this->removePrevious($state);
        $state['sourceValues'] = [];
        $state = $this->ensureGoods($state, $mapping['goods'] ?? []);
        foreach ($mapping['fields'] ?? [] as $field) {
            if ($field['field'] === null || $field['address'] === null) continue;
            $state = $this->fillField($state, $field, $documentIds);
        }
        $state = $this->borderOffice($state);
        $state = $this->deliveryPlace($state, $mapping['fields'] ?? []);
        return $this->fillDocumentRecords($state, $mapping['documentRecords'] ?? []);
    }

    /** Incoterms codes that may be followed by the named place. */
    private const INCOTERMS = 'EXW|FCA|FAS|FOB|CFR|CIF|CPT|CIP|DAP|DPU|DDP|DAT|DDU|DAF|DES|DEQ';

    /** Graph 20 place from the quote of the delivery code («EXW PRICE China» → «China») when the model gave no place. */
    public static function placeFromQuote(string $quote): ?string
    {
        $skip = '(?:(?:PRICE|PRICES|TERMS?|BASIS|INCOTERMS(?:\s*20\d\d)?|ИНКОТЕРМС(?:\s*20\d\d)?|УСЛОВИЯ|ПОСТАВКИ|ЦЕНА)[\s,:\-]*)*';
        if (!preg_match('/(?<![\p{L}])(?:' . self::INCOTERMS . ')(?![\p{L}])[\s,:\-]*' . $skip . '([\p{L}][\p{L}\s.\'\-]{0,40}?)\s*(?=$|[,;:()\d\n]|\s(?:INCOTERMS|ИНКОТЕРМС|PRICE|TERMS?)\b)/iu', $quote, $m)) return null;
        $place = trim($m[1], " .-'");
        if (preg_match('/(?<![\p{L}])(?:если|иное|иначе|указан\p{L}*|согласно|unless|otherwise|stated|specified|indicated|as\s+per)(?![\p{L}])/iu', $place)) return null;
        return mb_strlen($place) >= 2 ? $place : null;
    }

    /** The selected quote of the delivery code first, then its other quotes: a contract caveat does not hide «EXW Dongying» of the invoice. */
    public static function placeFromFields(array $fields): ?string
    {
        $quotes = [];
        foreach ($fields as $field) if (($field['field'] ?? null) === 'declaration.deliveryCode') {
            $quotes[] = $field['selected']['quote'] ?? null;
            foreach ($field['candidates'] ?? [] as $candidate) $quotes[] = $candidate['quote'] ?? null;
        }
        foreach (array_unique(array_filter($quotes, 'is_string')) as $quote) if (($place = self::placeFromQuote($quote)) !== null) return $place;
        return null;
    }

    private function deliveryPlace(array $state, array $fields): array
    {
        $address = 'declaration/_/deliveryPlace';
        if (!Conditions::missing($state['draft']['declaration']['deliveryPlace'] ?? null) || $this->userOwned($state, $address, null)) return $state;
        $place = self::placeFromFields($fields);
        if ($place !== null) {
            $state['draft']['declaration']['deliveryPlace'] = $place;
            $state['draft']['fieldStates'][$address] = ['status' => 'auto', 'candidateId' => null, 'evidenceIds' => $state['draft']['fieldStates']['declaration/_/deliveryCode']['evidenceIds'] ?? [], 'conflict' => false, 'needsReview' => true];
            return $state;
        }
        return $state;
    }

    /**
     * Graph 29 without an office code: the crossing point named in the documents is matched to the customs
     * offices (BorderOffices). One office is filled in; several become variants the user chooses from.
     */
    private function borderOffice(array $state): array
    {
        $declaration = $state['draft']['declaration'];
        $name = $declaration['borderOfficeName'] ?? null;
        $address = 'declaration/_/borderOfficeCode';
        if (!Conditions::missing($declaration['borderOfficeCode'] ?? null) || !is_string($name) || trim($name) === '') return $state;
        if ($this->userOwned($state, $address, null)) return $state;
        $codes = \Customs\Domain\BorderOffices::resolve($name);
        if ($codes === []) return $state;
        $evidence = $state['draft']['fieldStates']['declaration/_/borderOfficeName']['evidenceIds'] ?? [];
        $ids = [];
        foreach ($codes as $code) {
            $id = self::PREFIX . substr(hash('sha256', $address . '|office|' . $code), 0, 20);
            $state['candidates'][$id] = ['id' => $id, 'address' => $address, 'fieldId' => 'declaration.borderOfficeCode', 'entityId' => null, 'value' => $code, 'unit' => null, 'valid' => true, 'issues' => [], 'evidenceIds' => $evidence, 'rank' => null];
            $ids[] = $id;
        }
        $single = count($codes) === 1;
        if ($single) $state['draft']['declaration']['borderOfficeCode'] = $codes[0];
        if ($single && Conditions::missing($declaration['borderOfficeCountry'] ?? null)) $state['draft']['declaration']['borderOfficeCountry'] = 'KZ';
        $state['draft']['fieldStates'][$address] = ['status' => $single ? 'auto' : 'unknown', 'candidateId' => $single ? $ids[0] : null, 'evidenceIds' => $evidence, 'conflict' => !$single, 'needsReview' => !$single];
        return $state;
    }

    private function fillField(array $state, array $field, array $documentIds): array
    {
        // A saved mapping may still name a field the form no longer has (graph 41 second unit, graph 39 quota amount).
        if (!isset($this->registry->fields()[$field['field']])) return $state;
        $definition = $this->registry->field($field['field']);
        [$scope, $key, $type] = self::CALCULATED_INPUTS[$field['field']] ?? [$definition['scope'], $definition['key'], $definition['type']];
        // A calculated graph (22 = sum of graph 42) keeps the document values only for reconciliation.
        if (in_array('calculated', $definition['acquisition'], true) && !isset(self::CALCULATED_INPUTS[$field['field']])) return $this->sourceValues($state, $field, $type, $definition);
        $address = Draft::address($scope, $field['entityId'], $key);
        $selectedIndex = $field['selected']['candidate'] ?? null;
        $groups = [];
        $selectedId = null;
        foreach ($field['candidates'] as $index => $candidate) {
            $evidenceId = self::PREFIX . 'ev-' . substr(hash('sha256', $address . '|' . $index . '|' . $candidate['quote']), 0, 20);
            $state['evidence'][$evidenceId] = [
                'documentId' => $documentIds[QuoteVerifier::normalize((string) $candidate['fileName'])] ?? null,
                'documentName' => $candidate['fileName'] ?? $candidate['documentCode'],
                'page' => $candidate['page'],
                'quote' => $candidate['quote'],
                'kind' => 'document',
            ];
            $value = \Customs\Domain\PartyText::normalize($field['field'], $field['entityId'] ?? null, $this->draftValue($type, $definition, $candidate));
            $issues = $candidate['verified'] ? [] : [self::issue($candidate['rejectReason'])];
            if ($candidate['verified'] && $value === null) $issues[] = 'Значение не удалось привести к типу поля.';
            $value ??= $candidate['value'];
            // Verified variants with the same value form one variant carrying every source; rejected ones stay apart.
            $group = $issues === [] ? 'v|' . self::valueKey($value) : 'x|' . $index;
            $candidateId = self::PREFIX . substr(hash('sha256', $address . '|' . $group), 0, 20);
            $rank = $candidate['rank'] ?? null;
            $current = $state['candidates'][$candidateId] ?? null;
            if ($current === null || ($rank !== null && ($current['rank'] === null || $rank < $current['rank']))) {
                $state['candidates'][$candidateId] = [
                    'id' => $candidateId, 'address' => $address, 'fieldId' => $field['field'], 'entityId' => $field['entityId'],
                    'value' => $value, 'unit' => null, 'valid' => $issues === [], 'issues' => $issues,
                    'evidenceIds' => $current['evidenceIds'] ?? [], 'rank' => $rank ?? $current['rank'] ?? null,
                ];
            }
            $state['candidates'][$candidateId]['evidenceIds'][] = $evidenceId;
            if ($issues === []) $groups[$group] = true;
            if ($selectedIndex === $index && $issues === []) $selectedId = $candidateId;
        }
        $selectedEvidence = $selectedId === null ? [] : $state['candidates'][$selectedId]['evidenceIds'];
        if ($selectedId === null) return $state;
        $row =& $this->draft->entity($state['draft'], $scope, $field['entityId']);
        if ($this->userOwned($state, $address, $row[$key] ?? null)) { unset($row); return $state; }
        $row[$key] = $state['candidates'][$selectedId]['value'];
        unset($row);
        // The mapping compares raw text; after merging equal values one verified variant is no conflict.
        $conflict = $field['status'] === 'conflict' && count($groups) > 1;
        $state['draft']['fieldStates'][$address] = ['status' => 'auto', 'candidateId' => $selectedId, 'evidenceIds' => $selectedEvidence, 'conflict' => $conflict, 'needsReview' => $conflict];
        return $state;
    }

    /** Graph 44: one record per document block (fm-doc-<blockId>); number "н/д" / today's date when not found, status "default"; presentation code 1. */
    private function fillDocumentRecords(array $state, array $records): array
    {
        $dateRequired = [];
        foreach (Registry::resource('catalogs')['lists']['documentKinds'] as $kind) $dateRequired[$kind['code']] = $kind['dateRequired'] ?? true;
        foreach ($records as $record) {
            $id = self::PREFIX . 'doc-' . $record['documentId'];
            $existing = null;
            foreach ($state['draft']['documents'] as $index => $row) if ($row['id'] === $id) $existing = $index;
            if ($existing === null) {
                $state['draft']['documents'][] = ['id' => $id, ...$this->draft->row('document'), 'kind' => $record['code'], 'name' => $record['name'], 'dateRequired' => $dateRequired[$record['code']] ?? true, 'documentIds' => [$record['fileId'] ?? $record['documentId']], 'goodsIds' => [], 'classifierVersion' => (new \Customs\Domain\Classifiers())->version()];
                $existing = array_key_last($state['draft']['documents']);
            }
            foreach (['number', 'date'] as $part) {
                $address = Draft::address('document', $id, $part);
                if ($this->userOwned($state, $address, $state['draft']['documents'][$existing][$part] ?? null)) continue;
                $state['draft']['documents'][$existing][$part] = $record[$part]['value'];
                $evidenceIds = [];
                if ($record[$part]['status'] === 'found') {
                    $evidenceId = self::PREFIX . 'ev-' . substr(hash('sha256', $address . '|' . $record[$part]['quote']), 0, 20);
                    $state['evidence'][$evidenceId] = ['documentId' => $record['fileId'] ?? $record['documentId'], 'documentName' => $record['fileName'], 'page' => $record[$part]['page'], 'quote' => $record[$part]['quote'], 'kind' => 'document'];
                    $evidenceIds = [$evidenceId];
                }
                $state['draft']['fieldStates'][$address] = ['status' => $record[$part]['status'] === 'found' ? 'auto' : 'default', 'candidateId' => null, 'evidenceIds' => $evidenceIds, 'conflict' => false, 'needsReview' => false];
            }
            // Graph 44 presentation code is not shown on the form; documents attached to the session are presented.
            $address = Draft::address('document', $id, 'presentationCode');
            if (Conditions::missing($state['draft']['documents'][$existing]['presentationCode'] ?? null) || !$this->userOwned($state, $address, $state['draft']['documents'][$existing]['presentationCode'] ?? null)) {
                $state['draft']['documents'][$existing]['presentationCode'] = '1';
                $state['draft']['fieldStates'][$address] = ['status' => 'profile', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
            }
        }
        $current = array_map(static fn(array $record): string => self::PREFIX . 'doc-' . $record['documentId'], $records);
        $state['draft']['documents'] = array_values(array_filter($state['draft']['documents'], static fn(array $row): bool => !str_starts_with($row['id'], self::PREFIX . 'doc-') || in_array($row['id'], $current, true)));
        return $state;
    }

    /** One draft goods row per verified invoice line: goods-1, goods-2, ... */
    private function ensureGoods(array $state, array $goods): array
    {
        $existing = array_column($state['draft']['goods'], 'id');
        foreach ($goods as $line) {
            if ($line['status'] !== 'found') continue;
            $id = 'goods-' . $line['line'];
            if (!in_array($id, $existing, true)) { $state['draft']['goods'][] = ['id' => $id, ...$this->draft->row('goods')]; $existing[] = $id; }
        }
        usort($state['draft']['goods'], static fn(array $a, array $b): int => self::goodsOrder($a['id']) <=> self::goodsOrder($b['id']));
        return $state;
    }

    /** Drops variants of an earlier mapping run and clears values it filled, unless the user took them over. */
    private function removePrevious(array $state): array
    {
        foreach ($state['draft']['fieldStates'] as $address => $meta) {
            if (($meta['status'] ?? null) !== 'auto' || !str_starts_with((string) ($meta['candidateId'] ?? ''), self::PREFIX)) continue;
            [$scope, $entityId, $key] = explode('/', $address, 3);
            try {
                $row =& $this->draft->entity($state['draft'], $scope, $entityId === '_' ? null : $entityId);
                $row[$key] = null;
                unset($row);
            } catch (ApiError) {}
            $state['draft']['fieldStates'][$address] = ['status' => 'unknown', 'candidateId' => null, 'evidenceIds' => [], 'conflict' => false, 'needsReview' => false];
        }
        $state['candidates'] = array_filter($state['candidates'] ?? [], static fn(string $id): bool => !str_starts_with($id, self::PREFIX), ARRAY_FILTER_USE_KEY);
        $state['evidence'] = array_filter($state['evidence'] ?? [], static fn(string $id): bool => !str_starts_with($id, self::PREFIX), ARRAY_FILTER_USE_KEY);
        return $state;
    }

    /** A value the user typed or chose wins over mapping; an emptied field does not block autofill. */
    private function userOwned(array $state, string $address, mixed $value): bool
    {
        return in_array($state['draft']['fieldStates'][$address]['status'] ?? null, self::USER_STATUSES, true) && !Conditions::missing($value);
    }

    /** Comparison key for variant values: case, repeated whitespace and the marks .,; are ignored. */
    public static function valueKey(mixed $value): string
    {
        if (is_array($value)) return json_encode(array_map(self::valueKey(...), $value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (is_bool($value)) return $value ? 'true' : 'false';
        $text = mb_strtolower((string) $value);
        $text = preg_replace('/[.,;]+/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function draftValue(string $type, array $definition, array $candidate): mixed
    {
        $attempts = array_values(array_unique(array_filter([$candidate['normalized'] ?? null, $candidate['value']], static fn(?string $text): bool => $text !== null && trim($text) !== '')));
        // A code field keeps the catalog code: the printed name or a synonym ("AIR", "Ex Works") resolves to its entry.
        $catalogs = Registry::resource('catalogs');
        $catalog = $type === 'code' ? ($catalogs['fieldCatalogs'][$definition['id']] ?? null) : null;
        if ($catalog !== null) {
            $codes = array_column($catalogs['lists'][$catalog], 'code');
            foreach ($attempts as $raw) {
                $code = $this->normalizer->value($definition, $raw, null, '');
                if (is_string($code) && in_array($code, $codes, true)) return $code;
                if (in_array(strtoupper(trim($raw)), $codes, true)) return strtoupper(trim($raw));
            }
        }
        if (($definition['unit'] ?? null) === 'kg') return $this->mass($candidate);
        foreach ($attempts as $raw) {
            try {
                return match ($type) {
                    'string', 'identifier' => trim(preg_replace('/\s+/u', ' ', $this->translated($definition, $candidate)) ?? ''),
                    'integer' => (int) (QuoteVerifier::number($raw) ?? throw new ApiError('VALUE_INVALID', 'not a number')),
                    'decimal' => $this->normalizer->decimal(['type' => 'decimal'], preg_replace('/[^\d.,\s\x{00A0}]/u', '', $raw) ?? $raw, null, ''),
                    'date' => $this->normalizer->date($raw),
                    'boolean' => $this->normalizer->value(['type' => 'boolean'], $raw, null, ''),
                    'code' => $definition['id'] === 'goods.commodityCode' ? (preg_replace('/\D/', '', $raw) ?: throw new ApiError('VALUE_INVALID', 'empty')) : ($raw === ($candidate['normalized'] ?? null) ? strtoupper(trim($raw)) : trim($raw)),
                    'string-list', 'code-list' => array_values(array_filter(array_map('trim', preg_split('/[,;\n]+/u', $raw) ?: []))),
                    default => trim($raw),
                };
            } catch (ApiError) {}
        }
        return null;
    }

    /** Graph 31 is written in Russian: the description fields take the translation the model gives in "normalized". */
    public const TRANSLATED = ['goods.description', 'goods.purpose', 'goods.material', 'goods.composition', 'goods.characteristics', 'goods.descriptionUnit'];

    private function translated(array $definition, array $candidate): string
    {
        $russian = $candidate['normalized'] ?? null;
        // Graph 20: the place of delivery is written in Russian capitals (АЛМАТЫ), as the model gives it in "normalized".
        if ($definition['id'] === 'declaration.deliveryPlace') return is_string($russian) && preg_match('/\p{Cyrillic}/u', $russian) ? mb_strtoupper(trim($russian)) : (string) $candidate['value'];
        if (!in_array($definition['id'], self::TRANSLATED, true)) return (string) $candidate['value'];
        $text = is_string($russian) && preg_match('/\p{Cyrillic}/u', $russian) ? $russian : (string) $candidate['value'];
        return self::russianPart($text);
    }

    /** «COUPLING / Эластичная муфта» → «Эластичная муфта»: a bilingual name keeps its Russian parts only. */
    public static function russianPart(string $text): string
    {
        $parts = preg_split('/\s+\/\s+/u', trim($text)) ?: [];
        if (count($parts) < 2) return $text;
        $russian = array_values(array_filter($parts, static fn(string $part): bool => (bool) preg_match('/\p{Cyrillic}/u', $part)));
        $foreign = array_filter($parts, static fn(string $part): bool => !preg_match('/\p{Cyrillic}/u', $part) && (bool) preg_match('/\p{Latin}/u', $part));
        return $russian !== [] && $foreign !== [] && count($russian) + count($foreign) === count($parts) ? implode(' / ', $russian) : $text;
    }

    /** Verified document values of a calculated field: {document, value} per source, for review warnings. */
    private function sourceValues(array $state, array $field, string $type, array $definition): array
    {
        $address = Draft::address($definition['scope'], $field['entityId'], $definition['key']);
        foreach ($field['candidates'] as $candidate) {
            if (!$candidate['verified']) continue;
            $value = $this->draftValue($type, $definition, $candidate);
            if ($value === null) continue;
            $entry = ['document' => (string) ($candidate['fileName'] ?? $candidate['documentCode']), 'documentCode' => $candidate['documentCode'] ?? null, 'value' => $value];
            if (!in_array($entry, $state['sourceValues'][$address] ?? [], true)) $state['sourceValues'][$address][] = $entry;
        }
        return $state;
    }

    /**
     * Mass in kilograms: the printed number in the unit printed next to it (т, g, lb), times unitCount when the
     * document gives only the weight of one unit. The model's own conversion is not trusted.
     */
    private function mass(array $candidate): ?string
    {
        $printed = (string) $candidate['value'];
        $number = null;
        foreach (array_filter([$printed, $candidate['normalized'] ?? null]) as $text) {
            if (!preg_match('/\d[\d\s\x{00A0}\x{202F}]*(?:[.,]\d+)*/u', (string) $text, $token)) continue;
            $digits = trim($token[0]);
            try { $number = BigDecimal::of($this->normalizer->decimal(['type' => 'decimal'], $digits, null, '')); break; }
            catch (\Throwable) {}
        }
        if ($number === null) return null;
        $code = preg_match('/(\p{L}+)\.?\s*$/u', $printed, $match) ? MassNormalizer::unit($match[1]) : null;
        if ($code === null && preg_match('/' . preg_quote($digits, '/') . '\s*(\p{L}+)/u', (string) ($candidate['quote'] ?? ''), $match)) $code = MassNormalizer::unit($match[1]);
        if (($candidate['unitCount'] ?? null) !== null) {
            try { $number = $number->multipliedBy(BigDecimal::of((string) $candidate['unitCount'])); }
            catch (\Throwable) { return null; }
        }
        return (string) MassNormalizer::toKg($number, $code ?? 'kg')->strippedOfTrailingZeros();
    }

    private static function issue(?string $reason): string
    {
        return match ($reason) {
            'quote_not_found' => 'Цитата не найдена в тексте документа.',
            'value_not_in_quote' => 'Значение отсутствует в приведённой цитате.',
            'unknown_document' => 'Документ не найден среди распознанных.',
            'unknown_line' => 'Строка товара не найдена в инвойсе.',
            'other_transport_leg' => 'Документ относится к другому участку перевозки.',
            default => 'Вариант не прошёл проверку.',
        };
    }

    private static function goodsOrder(string $id): int
    {
        return preg_match('/^goods-(\d+)$/', $id, $match) ? (int) $match[1] : PHP_INT_MAX;
    }
}
