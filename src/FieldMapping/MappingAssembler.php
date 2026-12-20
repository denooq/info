<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Domain\Classifiers;

/**
 * Turns the model answer into mapping.json: verifies every citation against ocr.json, binds goods fields
 * to verified invoice lines, applies document priority per field and builds one graph 44 record per file.
 */
final class MappingAssembler
{
    public const FILE = 'mapping.json';
    public const VERSION = 'field-mapping-v1';
    private const PACKING_LIST = '04131';
    public const INVOICE = '04021';
    public const NOT_AVAILABLE = 'н/д';
    public const TRANSPORT_LEGS = ['first', 'last', 'single', 'unknown'];
    /** Graphs filled from the first leg of the carriage (15, 17) and from the last one (18, 26). */
    private const LEG_GRAPHS = ['15a' => 'first', '17a' => 'first', '18' => 'last', '26' => 'last'];

    public function __construct(private readonly FieldCatalog $catalog = new FieldCatalog()) {}

    /** @param array $model ModelMapping::run() result */
    public function assemble(array $ocr, array $model, string $today): array
    {
        $verifier = new QuoteVerifier($ocr);
        $model['documentRecords'] = self::withFileNames($model['documentRecords'] ?? [], $verifier);
        $presentCodes = [];
        foreach ($ocr['documents'] ?? [] as $document) if (($document['status'] ?? null) === 'recognized' && is_string($document['documentCode'] ?? null)) $presentCodes[] = $document['documentCode'];
        $presentCodes = array_values(array_unique($presentCodes));

        $goods = $this->goods($model['goodsLines'] ?? [], $verifier);
        $lines = array_column(array_filter($goods, static fn(array $line): bool => $line['status'] === 'found'), 'line');
        $hasInvoice = $verifier->documentsWithCode(self::INVOICE) !== [];

        $targets = []; $byField = [];
        foreach ($this->catalog->targets() as $target) { $targets[$target['graphId'] . '|' . $target['field']] = $target; $byField[$target['field']][] = $target; }
        $legs = [];
        foreach ($model['documentRecords'] ?? [] as $record) if (($record['transportLeg'] ?? null) !== null) $legs[QuoteVerifier::normalize($record['fileName'])] = $record['transportLeg'];
        $buckets = [];
        $unmatched = [];
        foreach ($model['candidates'] ?? [] as $candidate) {
            $key = $candidate['graphId'] . '|' . $candidate['field'];
            $target = $targets[$key] ?? null;
            // A field of exactly one graph under another graph number («goods.grossMass» marked 31) belongs to its own graph.
            if ($target === null && count($byField[$candidate['field']] ?? []) === 1) { $target = $byField[$candidate['field']][0]; $candidate['graphId'] = $target['graphId']; $key = $target['graphId'] . '|' . $candidate['field']; }
            if ($target === null) { $unmatched[] = [...$candidate, 'rejectReason' => 'unknown_field']; continue; }
            // A tax number quoted with its label («БИН 1503…») is checked and kept as the number itself.
            if ($candidate['field'] === 'party.taxId' && is_string($candidate['value'] ?? null)) $candidate['value'] = \Customs\Domain\PartyText::normalize('party.taxId', null, $candidate['value']);
            $check = ($candidate['at'] ?? null) !== null
                ? $verifier->verifyAt($candidate['at'], $candidate['value'], $target['type'])
                : $verifier->verify($candidate['fileName'], $candidate['documentCode'], $candidate['page'], $candidate['quote'], $candidate['value'], $target['type']);
            $line = self::byLine($target) ? $candidate['line'] : null;
            $entry = [
                'value' => self::compact($candidate['value']),
                'normalized' => $candidate['normalized'],
                'documentCode' => $check['documentCode'],
                'fileName' => $check['fileName'],
                'page' => $check['page'],
                'quote' => $check['quote'] ?? $candidate['quote'],
                'verified' => $check['verified'],
                'rejectReason' => $check['reason'],
                'pageCorrected' => $check['pageCorrected'],
                'trailer' => $candidate['trailer'] ?? false,
                'unitCount' => $candidate['unitCount'] ?? null,
                'transportLeg' => self::isTransport($check['documentCode']) && $check['fileName'] !== null ? ($legs[QuoteVerifier::normalize($check['fileName'])] ?? 'unknown') : null,
            ];
            if (self::byLine($target) && $entry['verified'] && !in_array($line, $lines, true)) {
                $entry['verified'] = false;
                $entry['rejectReason'] = 'unknown_line';
            }
            $buckets[$key . '|' . ($line ?? '')][] = $entry;
        }

        $selector = new PrioritySelector();
        $fields = [];
        foreach ($this->catalog->graphs() as $graph) {
            $graphTargets = array_values(array_filter($targets, static fn(array $target): bool => $target['graphId'] === $graph['id']));
            if ($graphTargets === []) {
                if ($graph['id'] === '44') continue;
                $fields[] = ['graphId' => $graph['id'], 'graphTitle' => $graph['title'], 'field' => null, 'label' => null, 'line' => null, 'entityId' => null, 'address' => null, 'priority' => [], 'candidates' => [], 'selected' => null, 'status' => $graph['fillMode'] === 'not_applicable' ? 'not_applicable' : 'calculated', 'reason' => null];
                continue;
            }
            foreach ($graphTargets as $target) {
                $targetLines = self::byLine($target) ? ($lines === [] ? [null] : $lines) : [null];
                foreach ($targetLines as $line) {
                    $location = FieldCatalog::address($target, $line);
                    $bucket = self::byTransportLeg($target['graphId'], $buckets[$target['graphId'] . '|' . $target['field'] . '|' . ($line ?? '')] ?? []);
                    $choice = $selector->select(self::byGoodsCount($target, count($lines)), $bucket, $presentCodes);
                    if ($target['graphId'] === '18' && $target['field'] === 'transport.registration') $choice = self::withTrailers($choice);
                    $field = [
                        'graphId' => $target['graphId'],
                        'graphTitle' => $target['graphTitle'],
                        'field' => $target['field'],
                        'label' => $target['label'],
                        'line' => $line,
                        'entityId' => $location['entityId'],
                        'address' => $location['address'],
                        ...$choice,
                    ];
                    if (self::byLine($target) && $line === null) {
                        $field['status'] = 'not_found';
                        $field['reason'] = $hasInvoice ? 'no_goods_lines' : 'no_invoice';
                        $field['selected'] = null;
                        $field['address'] = null;
                    }
                    $fields[] = $field;
                }
            }
        }

        $records = $this->documentRecords($ocr, $model['documentRecords'] ?? [], $verifier, $today);
        $summary = [];
        foreach ($fields as $field) $summary[$field['status']] = ($summary[$field['status']] ?? 0) + 1;
        foreach ($records as $record) foreach (['number', 'date'] as $part) $summary['graph44_' . $record[$part]['status']] = ($summary['graph44_' . $record[$part]['status']] ?? 0) + 1;
        ksort($summary);

        return [
            'version' => self::VERSION,
            'status' => 'completed',
            'error' => null,
            'promptVersion' => MappingRequestBuilder::PROMPT_VERSION,
            'provider' => $model['provider'] ?? null,
            'model' => $model['model'] ?? null,
            'usage' => $model['usage'] ?? [],
            'requests' => $model['requests'] ?? [],
            'summary' => $summary,
            'goods' => $goods,
            'fields' => $fields,
            'documentRecords' => $records,
            'unmatched' => $unmatched,
            'malformed' => $model['malformed'] ?? [],
        ];
    }

    /** mapping.json for a failed AI step: no field is claimed as not found. */
    public static function failed(array $error, ?string $provider, ?string $model): array
    {
        return ['version' => self::VERSION, 'status' => 'failed', 'error' => $error, 'promptVersion' => MappingRequestBuilder::PROMPT_VERSION, 'provider' => $provider, 'model' => $model, 'usage' => [], 'requests' => [], 'summary' => [], 'goods' => [], 'fields' => [], 'documentRecords' => [], 'unmatched' => [], 'malformed' => []];
    }

    private function goods(array $goodsLines, QuoteVerifier $verifier): array
    {
        $result = [];
        $seen = [];
        foreach ($goodsLines as $line) {
            $at = $line['at'] ?? null;
            $invoice = $at !== null ? $verifier->documentAt($at['document']) : $verifier->document($line['fileName'], $line['documentCode'] ?? self::INVOICE);
            if ($invoice === null && $at === null && count($verifier->documentsWithCode(self::INVOICE)) === 1) $invoice = $verifier->documentsWithCode(self::INVOICE)[0];
            $entry = ['line' => $line['line'], 'description' => self::compact($line['description']), 'documentCode' => $invoice['documentCode'] ?? $line['documentCode'], 'fileName' => $invoice['fileName'] ?? $line['fileName'], 'page' => $line['page'], 'quote' => $line['quote'], 'status' => 'found', 'reason' => null];
            if ($invoice === null || $invoice['documentCode'] !== self::INVOICE) { $entry['status'] = 'rejected'; $entry['reason'] = 'not_invoice'; }
            elseif (preg_match('/^\s*(итого|всего|total|sum)\b/iu', $line['description'])) { $entry['status'] = 'rejected'; $entry['reason'] = 'total_row'; }
            elseif (isset($seen[$line['line']])) { $entry['status'] = 'rejected'; $entry['reason'] = 'duplicate_line'; }
            else {
                $check = $at !== null ? $verifier->verifyAt($at, null) : $verifier->verify($invoice['fileName'], self::INVOICE, $line['page'], $line['quote'], null);
                if ($at !== null) $entry['quote'] = $check['quote'];
                if (!$check['verified']) { $entry['status'] = 'rejected'; $entry['reason'] = $check['reason']; }
                else $entry['page'] = $check['page'];
            }
            if ($entry['status'] === 'found') $seen[$line['line']] = true;
            $result[] = $entry;
        }
        usort($result, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);
        return $result;
    }

    /** One graph 44 record per document block; number "н/д" and today's date when not verified. */
    private function documentRecords(array $ocr, array $records, QuoteVerifier $verifier, string $today): array
    {
        $byFile = [];
        foreach ($records as $record) $byFile[QuoteVerifier::normalize($record['fileName'])] ??= $record;
        $classifiers = new Classifiers();
        $result = [];
        foreach ($ocr['documents'] ?? [] as $document) {
            $record = $byFile[QuoteVerifier::normalize($document['fileName'])] ?? null;
            $code = $document['documentCode'];
            $number = ['value' => self::NOT_AVAILABLE, 'status' => 'default', 'quote' => null, 'page' => null, 'reason' => 'not_found'];
            $date = ['value' => $today, 'status' => 'default', 'quote' => null, 'page' => null, 'reason' => 'not_found'];
            if ($record !== null && $document['status'] === 'recognized') {
                if ($record['number'] !== null) {
                    $quote = $record['numberQuote'] ?? $record['number'];
                    $check = ($record['numberAt'] ?? null) !== null ? self::inDocument($verifier->verifyAt($record['numberAt'], $record['number']), $document) : $verifier->verify($document['fileName'], $code, $record['page'], $quote, $record['number']);
                    $quote = $check['quote'] ?? $quote;
                    $number = $check['verified']
                        ? ['value' => self::compact($record['number']), 'status' => 'found', 'quote' => $quote, 'page' => $check['page'], 'reason' => null]
                        : [...$number, 'reason' => $check['reason']];
                }
                if ($record['date'] !== null) {
                    $valid = \DateTimeImmutable::createFromFormat('!Y-m-d', $record['date']);
                    $check = match (true) {
                        ($record['dateAt'] ?? null) !== null => self::dateAt($verifier, $record['dateAt'], $record['date'], $document),
                        $record['dateQuote'] === null => ['verified' => false, 'reason' => 'quote_not_found', 'page' => null],
                        default => $verifier->verify($document['fileName'], $code, $record['page'], $record['dateQuote'], null),
                    };
                    if ($valid === false || $valid->format('Y-m-d') !== $record['date']) $date = [...$date, 'reason' => 'invalid_date'];
                    elseif ($check['verified']) $date = ['value' => $record['date'], 'status' => 'found', 'quote' => $check['quote'] ?? $record['dateQuote'], 'page' => $check['page'], 'reason' => null];
                    else $date = [...$date, 'reason' => $check['reason']];
                }
            }
            $kind = is_string($code) ? $classifiers->document($code) : null;
            $result[] = ['documentId' => $document['documentId'], 'fileId' => $document['fileId'] ?? $document['documentId'], 'fileName' => $document['fileName'], 'code' => $code, 'name' => $kind['name'] ?? $document['documentName'] ?? null, 'number' => $number, 'date' => $date, 'transportLeg' => self::isTransport(is_string($code) ? $code : null) ? ($record['transportLeg'] ?? 'unknown') : null];
        }
        return $result;
    }

    /** field-mapping-v3 names the document of a graph 44 record by its alias: resolve it to the file name. */
    private static function withFileNames(array $records, QuoteVerifier $verifier): array
    {
        foreach ($records as &$record) {
            if (($record['fileName'] ?? null) !== null || ($record['document'] ?? null) === null) continue;
            $record['fileName'] = $verifier->documentAt($record['document'])['fileName'] ?? null;
        }
        unset($record);
        return array_values(array_filter($records, static fn(array $record): bool => ($record['fileName'] ?? null) !== null));
    }

    /** A graph 44 label must point into the record's own document. */
    private static function inDocument(array $check, array $document): array
    {
        if ($check['fileName'] === null || QuoteVerifier::normalize($check['fileName']) === QuoteVerifier::normalize($document['fileName'])) return $check;
        return [...$check, 'verified' => false, 'reason' => 'other_document'];
    }

    /** The date line must carry the year of the date (four digits, or two in «16.11.26»). */
    private static function dateAt(QuoteVerifier $verifier, array $at, string $date, array $document): array
    {
        $check = self::inDocument($verifier->verifyAt($at, substr($date, 0, 4)), $document);
        if ($check['verified'] || $check['reason'] === 'other_document' || $check['reason'] === 'line_not_found') return $check;
        $short = self::inDocument($verifier->verifyAt($at, substr($date, 2, 2)), $document);
        return $short['verified'] ? $short : $check;
    }

    /** Goods fields are filled per invoice line; a shipment field of a goods graph (containers, mass totals) once. */
    private static function byLine(array $target): bool
    {
        return $target['scope'] === 'goods' && $target['fieldScope'] === 'goods';
    }

    /** Gross mass of several goods comes from the packing list (per item); the waybill total goes to one item only. */
    public static function byGoodsCount(array $target, int $goods): array
    {
        if ($target['field'] !== 'goods.grossMass' || $goods < 2) return $target;
        // The packing list may share a rank with the waybills: it moves to its own first rank.
        $packing = [];
        $others = [];
        foreach ($target['priority'] as $level) {
            if (!in_array(self::PACKING_LIST, $level['codes'], true)) { $others[] = $level; continue; }
            $packing[] = [...$level, 'codes' => [self::PACKING_LIST]];
            $rest = array_values(array_diff($level['codes'], [self::PACKING_LIST]));
            if ($rest !== []) $others[] = [...$level, 'codes' => $rest];
        }
        $target['priority'] = array_map(static fn(array $level, int $index): array => [...$level, 'rank' => $index + 1], [...$packing, ...$others], array_keys([...$packing, ...$others]));
        return $target;
    }

    public static function isTransport(?string $code): bool
    {
        return $code !== null && (str_starts_with($code, '02') || $code === '09013');
    }

    /**
     * With several transport documents, a graph of one leg ignores the other leg: graphs 15/17 keep the
     * first or single leg, graphs 18/26 the last or single one. Unknown legs stay candidates, so differing
     * values end as a conflict for the user instead of a guess. One transport document is used as is.
     */
    private static function byTransportLeg(string $graphId, array $entries): array
    {
        $wanted = self::LEG_GRAPHS[$graphId] ?? null;
        if ($wanted === null) return $entries;
        $files = [];
        foreach ($entries as $entry) if ($entry['transportLeg'] !== null) $files[QuoteVerifier::normalize((string) $entry['fileName'])] = true;
        if (count($files) < 2) return $entries;
        $other = $wanted === 'first' ? 'last' : 'first';
        foreach ($entries as $index => $entry) {
            // A document of an unknown leg goes after the ones of the right leg at the same rank.
            if ($entry['transportLeg'] === 'unknown') $entries[$index]['deferred'] = true;
            if ($entry['transportLeg'] !== $other || !$entry['verified']) continue;
            $entries[$index]['verified'] = false;
            $entries[$index]['rejectReason'] = 'other_transport_leg';
        }
        return $entries;
    }

    /**
     * Graph 18 lists the tractor and its trailers ("944AKU11/994AQQ11"): verified trailers of the selected
     * document are appended to the selected tractor. Graph 21 keeps the tractor only.
     */
    private static function withTrailers(array $choice): array
    {
        if ($choice['selected'] === null) return $choice;
        $selected = $choice['candidates'][$choice['selected']['candidate']];
        if ($selected['trailer']) return $choice;
        $values = [$choice['selected']['value']];
        foreach ($choice['candidates'] as $candidate) {
            if (!$candidate['trailer'] || !$candidate['verified'] || $candidate['fileName'] !== $selected['fileName']) continue;
            if (!in_array($candidate['value'], $values, true)) $values[] = $candidate['value'];
        }
        $choice['selected']['value'] = implode('/', $values);
        return $choice;
    }

    private static function compact(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
