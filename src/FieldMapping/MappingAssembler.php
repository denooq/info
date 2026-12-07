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
    public const INVOICE = '04021';
    public const NOT_AVAILABLE = 'н/д';

    public function __construct(private readonly FieldCatalog $catalog = new FieldCatalog()) {}

    /** @param array $model ModelMapping::run() result */
    public function assemble(array $ocr, array $model, string $today): array
    {
        $verifier = new QuoteVerifier($ocr);
        $presentCodes = [];
        foreach ($ocr['documents'] ?? [] as $document) if (($document['status'] ?? null) === 'recognized' && is_string($document['documentCode'] ?? null)) $presentCodes[] = $document['documentCode'];
        $presentCodes = array_values(array_unique($presentCodes));

        $goods = $this->goods($model['goodsLines'] ?? [], $verifier);
        $lines = array_column(array_filter($goods, static fn(array $line): bool => $line['status'] === 'found'), 'line');
        $hasInvoice = $verifier->documentsWithCode(self::INVOICE) !== [];

        $targets = [];
        foreach ($this->catalog->targets() as $target) $targets[$target['graphId'] . '|' . $target['field']] = $target;
        $buckets = [];
        $unmatched = [];
        foreach ($model['candidates'] ?? [] as $candidate) {
            $key = $candidate['graphId'] . '|' . $candidate['field'];
            $target = $targets[$key] ?? null;
            if ($target === null) { $unmatched[] = [...$candidate, 'rejectReason' => 'unknown_field']; continue; }
            $check = $verifier->verify($candidate['fileName'], $candidate['documentCode'], $candidate['page'], $candidate['quote'], $candidate['value'], $target['type']);
            $line = $target['scope'] === 'goods' ? $candidate['line'] : null;
            $entry = [
                'value' => self::compact($candidate['value']),
                'normalized' => $candidate['normalized'],
                'documentCode' => $check['documentCode'],
                'fileName' => $check['fileName'],
                'page' => $check['page'],
                'quote' => $candidate['quote'],
                'verified' => $check['verified'],
                'rejectReason' => $check['reason'],
                'pageCorrected' => $check['pageCorrected'],
            ];
            if ($target['scope'] === 'goods' && $entry['verified'] && !in_array($line, $lines, true)) {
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
                $targetLines = $target['scope'] === 'goods' ? ($lines === [] ? [null] : $lines) : [null];
                foreach ($targetLines as $line) {
                    $location = FieldCatalog::address($target, $line);
                    $choice = $selector->select($target, $buckets[$target['graphId'] . '|' . $target['field'] . '|' . ($line ?? '')] ?? [], $presentCodes);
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
                    if ($target['scope'] === 'goods' && $line === null) {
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
            $invoice = $verifier->document($line['fileName'], $line['documentCode'] ?? self::INVOICE);
            if ($invoice === null && count($verifier->documentsWithCode(self::INVOICE)) === 1) $invoice = $verifier->documentsWithCode(self::INVOICE)[0];
            $entry = ['line' => $line['line'], 'description' => self::compact($line['description']), 'documentCode' => $invoice['documentCode'] ?? $line['documentCode'], 'fileName' => $invoice['fileName'] ?? $line['fileName'], 'page' => $line['page'], 'quote' => $line['quote'], 'status' => 'found', 'reason' => null];
            if ($invoice === null || $invoice['documentCode'] !== self::INVOICE) { $entry['status'] = 'rejected'; $entry['reason'] = 'not_invoice'; }
            elseif (preg_match('/^\s*(итого|всего|total|sum)\b/iu', $line['description'])) { $entry['status'] = 'rejected'; $entry['reason'] = 'total_row'; }
            elseif (isset($seen[$line['line']])) { $entry['status'] = 'rejected'; $entry['reason'] = 'duplicate_line'; }
            else {
                $check = $verifier->verify($invoice['fileName'], self::INVOICE, $line['page'], $line['quote'], null);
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
                    $check = $verifier->verify($document['fileName'], $code, $record['page'], $quote, $record['number']);
                    $number = $check['verified']
                        ? ['value' => self::compact($record['number']), 'status' => 'found', 'quote' => $quote, 'page' => $check['page'], 'reason' => null]
                        : [...$number, 'reason' => $check['reason']];
                }
                if ($record['date'] !== null) {
                    $valid = \DateTimeImmutable::createFromFormat('!Y-m-d', $record['date']);
                    $check = $record['dateQuote'] === null ? ['verified' => false, 'reason' => 'quote_not_found', 'page' => null] : $verifier->verify($document['fileName'], $code, $record['page'], $record['dateQuote'], null);
                    if ($valid === false || $valid->format('Y-m-d') !== $record['date']) $date = [...$date, 'reason' => 'invalid_date'];
                    elseif ($check['verified']) $date = ['value' => $record['date'], 'status' => 'found', 'quote' => $record['dateQuote'], 'page' => $check['page'], 'reason' => null];
                    else $date = [...$date, 'reason' => $check['reason']];
                }
            }
            $kind = is_string($code) ? $classifiers->document($code) : null;
            $result[] = ['documentId' => $document['documentId'], 'fileId' => $document['fileId'] ?? $document['documentId'], 'fileName' => $document['fileName'], 'code' => $code, 'name' => $kind['name'] ?? $document['documentName'] ?? null, 'number' => $number, 'date' => $date];
        }
        return $result;
    }

    private static function compact(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
