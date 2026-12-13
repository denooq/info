<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Http\ApiError;

/**
 * Tolerant parsing of the model JSON: repairs unambiguous shape drift (numeric graphId, numeric strings,
 * scalar values) and drops incomplete entries one by one with a "malformed" note instead of failing the run.
 */
final class ResponseParser
{
    private const SECTIONS = ['goodsLines', 'documentRecords', 'candidates'];

    /** @return array{goodsLines: list<array>, documentRecords: list<array>, candidates: list<array>, malformed: list<array{section: string, index: int, reason: string}>} */
    public function parse(array $json): array
    {
        $present = array_filter(self::SECTIONS, static fn(string $section): bool => is_array($json[$section] ?? null));
        if ($present === []) {
            throw new ApiError('INVALID_MODEL_RESPONSE', 'В ответе модели нет ни одного раздела результата.', 502, ['reason' => 'missing_sections']);
        }
        $result = ['goodsLines' => [], 'documentRecords' => [], 'candidates' => [], 'malformed' => []];
        foreach (self::SECTIONS as $section) {
            foreach (is_array($json[$section] ?? null) ? array_values($json[$section]) : [] as $index => $entry) {
                $parsed = is_array($entry) ? match ($section) {
                    'goodsLines' => $this->goodsLine($entry),
                    'documentRecords' => $this->documentRecord($entry),
                    'candidates' => $this->candidate($entry),
                } : 'not_an_object';
                if (is_string($parsed)) $result['malformed'][] = ['section' => $section, 'index' => $index, 'reason' => $parsed];
                else $result[$section][] = $parsed;
            }
        }
        return $result;
    }

    private function candidate(array $entry): array|string
    {
        $graphId = self::scalar($entry['graphId'] ?? null);
        $field = self::scalar($entry['field'] ?? null);
        $value = self::scalar($entry['value'] ?? null);
        $quote = self::scalar($entry['quote'] ?? null);
        $fileName = self::scalar($entry['fileName'] ?? null);
        $documentCode = self::scalar($entry['documentCode'] ?? null);
        foreach (['graphId' => $graphId, 'field' => $field, 'value' => $value, 'quote' => $quote] as $name => $item) {
            if ($item === null || trim($item) === '') return 'missing_' . $name;
        }
        if ($fileName === null && $documentCode === null) return 'missing_document';
        $line = $entry['line'] ?? null;
        if ($line !== null && !self::isPositiveInt($line)) return 'invalid_line';
        return [
            'graphId' => trim($graphId),
            'field' => trim($field),
            'line' => $line === null ? null : (int) $line,
            'value' => trim($value),
            'normalized' => self::nullableText($entry['normalized'] ?? null),
            'documentCode' => $documentCode === null ? null : trim($documentCode),
            'fileName' => $fileName === null ? null : trim($fileName),
            'page' => self::isPositiveInt($entry['page'] ?? null) ? (int) $entry['page'] : null,
            'quote' => $quote,
            'trailer' => ($entry['trailer'] ?? false) === true || ($entry['trailer'] ?? null) === 'true',
            'unitCount' => is_numeric($entry['unitCount'] ?? null) && (float) $entry['unitCount'] > 0 ? (string) $entry['unitCount'] : null,
        ];
    }

    private function goodsLine(array $entry): array|string
    {
        $line = $entry['line'] ?? null;
        $description = self::scalar($entry['description'] ?? null);
        $quote = self::scalar($entry['quote'] ?? null);
        if (!self::isPositiveInt($line)) return 'invalid_line';
        if ($description === null || trim($description) === '') return 'missing_description';
        if ($quote === null || trim($quote) === '') return 'missing_quote';
        return [
            'line' => (int) $line,
            'description' => trim($description),
            'documentCode' => self::nullableText($entry['documentCode'] ?? null),
            'fileName' => self::nullableText($entry['fileName'] ?? null),
            'page' => self::isPositiveInt($entry['page'] ?? null) ? (int) $entry['page'] : null,
            'quote' => $quote,
        ];
    }

    private function documentRecord(array $entry): array|string
    {
        $fileName = self::scalar($entry['fileName'] ?? null);
        if ($fileName === null || trim($fileName) === '') return 'missing_fileName';
        return [
            'fileName' => trim($fileName),
            'number' => self::nullableText($entry['number'] ?? null),
            'numberQuote' => self::nullableText($entry['numberQuote'] ?? null),
            'date' => self::nullableText($entry['date'] ?? null),
            'dateQuote' => self::nullableText($entry['dateQuote'] ?? null),
            'page' => self::isPositiveInt($entry['page'] ?? null) ? (int) $entry['page'] : null,
            'transportLeg' => self::transportLeg($entry['transportLeg'] ?? null),
        ];
    }

    /** first, last, single or unknown; anything else (or nothing) is unknown: the model must not guess. */
    private static function transportLeg(mixed $value): ?string
    {
        $text = self::nullableText($value);
        if ($text === null) return null;
        $text = strtolower($text);
        return in_array($text, MappingAssembler::TRANSPORT_LEGS, true) ? $text : 'unknown';
    }

    private static function scalar(mixed $value): ?string
    {
        if (is_string($value)) return $value;
        if (is_int($value) || is_float($value)) return (string) $value;
        if (is_bool($value)) return $value ? 'true' : 'false';
        return null;
    }

    private static function nullableText(mixed $value): ?string
    {
        $text = self::scalar($value);
        return $text === null || trim($text) === '' ? null : trim($text);
    }

    private static function isPositiveInt(mixed $value): bool
    {
        return (is_int($value) && $value > 0) || (is_string($value) && ctype_digit($value) && (int) $value > 0);
    }
}
