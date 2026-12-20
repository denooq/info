<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

/**
 * Accepts a model citation only when the quote is found in the OCR text of the named document
 * and the value occurs inside the quote. Comparison ignores case, whitespace, quote/dash variants
 * markdown table/heading markup and HTML tags; a long quote may also differ in spaces only.
 */
final class QuoteVerifier
{
    /** @var array<string, array> fileName => ocr document */
    private array $byFile = [];
    /** @var array<string, list<array>> documentCode => ocr documents */
    private array $byCode = [];
    /** @var array<string, array<int, string>> fileName => page => normalized text */
    private array $pages = [];
    private DocumentLines $lines;

    public function __construct(array $ocr)
    {
        $this->lines = new DocumentLines($ocr);
        foreach ($ocr['documents'] ?? [] as $document) {
            if (($document['status'] ?? null) !== 'recognized') continue;
            $this->byFile[self::normalize($document['fileName'])] = $document;
            if (is_string($document['documentCode'] ?? null)) $this->byCode[$document['documentCode']][] = $document;
            foreach ($document['pages'] as $page) $this->pages[$document['fileName']][(int) $page['page']] = self::normalize((string) $page['text']);
        }
    }

    /** Resolves the cited document: by file name first, by document code when it is unambiguous. */
    public function document(?string $fileName, ?string $documentCode): ?array
    {
        if ($fileName !== null && isset($this->byFile[self::normalize($fileName)])) return $this->byFile[self::normalize($fileName)];
        if ($documentCode !== null && count($this->byCode[$documentCode] ?? []) === 1) return $this->byCode[$documentCode][0];
        return null;
    }

    /** @return list<array> recognized OCR documents with this code */
    public function documentsWithCode(string $code): array
    {
        return $this->byCode[$code] ?? [];
    }

    /**
     * @return array{verified: bool, reason: ?string, documentCode: ?string, fileName: ?string, page: ?int, pageCorrected: bool}
     */
    public function verify(?string $fileName, ?string $documentCode, ?int $page, string $quote, ?string $value, string $type = 'string'): array
    {
        $document = $this->document($fileName, $documentCode);
        if ($document === null) return self::result(false, 'unknown_document', $documentCode, $fileName, $page);
        $file = $document['fileName'];
        $code = $document['documentCode'];
        $needle = trim(self::normalize($quote), " .,;:");
        if ($needle === '') return self::result(false, 'quote_not_found', $code, $file, $page);
        $foundPage = $this->find($file, $page, $needle, static fn(string $text): string => $text);
        // OCR and the model disagree on spaces inside table cells ("для гусеничного" vs "длягусеничного"):
        // a long enough quote is also accepted when its letters and digits occur in the same order on the page.
        if ($foundPage === null && mb_strlen(self::compact($needle)) >= self::COMPACT_MIN_LENGTH) $foundPage = $this->find($file, $page, self::compact($needle), self::compact(...));
        // A table value is often cited with its column header («QUANTITY(pcs) | 1») although the header and the cell
        // are in different rows of the OCR table: the cells are accepted when they occur on one page in this order.
        if ($foundPage === null && str_contains($quote, '|')) $foundPage = $this->findCells($file, $page, $quote);
        if ($foundPage === null) return self::result(false, 'quote_not_found', $code, $file, $page);
        if ($value !== null && !self::valueInQuote($value, $quote, $type)) return self::result(false, 'value_not_in_quote', $code, $file, $foundPage, $foundPage !== $page);
        return self::result(true, null, $code, $file, $foundPage, $page !== null && $foundPage !== $page);
    }

    /** Lines around a missed label that are still searched (counting errors of the model). */
    public const LINE_WINDOW = 2;
    /** Longest evidence quote cut from the source line around the value. */
    public const QUOTE_LENGTH = 250;

    /**
     * Verifies a value against the labelled line (field-mapping-v3): the label must name an existing line or range and
     * the value must occur in it under the quote rules; on a miss the lines up to LINE_WINDOW away are tried, nearest
     * first, and the line where the value is found becomes the source. A wide page search is deliberately not done:
     * a short value («1», «CN») occurs on almost every page.
     * @param array{document: string, page: int, from: int, to: int}|null $at
     * @return array{verified: bool, reason: ?string, documentCode: ?string, fileName: ?string, page: ?int, pageCorrected: bool, quote: ?string, at: ?string, lineCorrected: bool}
     */
    public function verifyAt(?array $at, ?string $value, string $type = 'string'): array
    {
        $document = $at === null ? null : $this->lines->document($at['document']);
        $lines = $document === null ? null : $this->lines->page($at['document'], $at['page']);
        // A block cut from a large file keeps the page number of the file (its only page may be 5): a label with
        // another page of a one-page document points at that page (field-mapping-v5).
        $pageCorrected = false;
        if ($lines === null && $document !== null && count($document['pages'] ?? []) === 1) {
            $at = [...$at, 'page' => (int) $document['pages'][0]['page']];
            $lines = $this->lines->page($at['document'], $at['page']);
            $pageCorrected = $lines !== null;
        }
        $base = ['verified' => false, 'reason' => 'line_not_found', 'documentCode' => $document['documentCode'] ?? null, 'fileName' => $document['fileName'] ?? null, 'page' => $at['page'] ?? null, 'pageCorrected' => $pageCorrected, 'quote' => null, 'at' => $at === null ? null : DocumentLines::label($at), 'lineCorrected' => false];
        if ($lines === null) return $base;
        $ranges = [[$at['from'], $at['to']]];
        for ($distance = 1; $distance <= self::LINE_WINDOW; $distance++) { $ranges[] = [$at['from'] - $distance, $at['from'] - $distance]; $ranges[] = [$at['to'] + $distance, $at['to'] + $distance]; }
        $cited = null;
        foreach ($ranges as $index => [$from, $to]) {
            $text = [];
            for ($number = $from; $number <= $to; $number++) { if (!isset($lines[$number])) continue 2; $text[] = $lines[$number]; }
            $text = implode(' ', $text);
            if ($index === 0) $cited = $text;
            if ($value !== null && !self::valueInQuote($value, $text, $type)) continue;
            $found = ['document' => $at['document'], 'page' => $at['page'], 'from' => $from, 'to' => $to];
            return [...$base, 'verified' => true, 'reason' => null, 'quote' => self::excerpt($text, $value), 'at' => DocumentLines::label($found), 'lineCorrected' => $index > 0];
        }
        // A rejected variant keeps the cited line, so the source window shows what the model pointed at.
        return [...$base, 'reason' => $cited === null ? 'line_not_found' : 'value_not_in_line', 'quote' => $cited === null ? null : self::excerpt($cited, $value)];
    }

    /** The source line as evidence, cut around the value to QUOTE_LENGTH characters. */
    public static function excerpt(string $text, ?string $value): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if (mb_strlen($text) <= self::QUOTE_LENGTH) return $text;
        $position = $value === null || trim($value) === '' ? false : mb_stripos($text, trim($value));
        $start = $position === false ? 0 : max(0, $position - intdiv(self::QUOTE_LENGTH, 3));
        $start = min($start, mb_strlen($text) - self::QUOTE_LENGTH);
        return ($start > 0 ? '…' : '') . trim(mb_substr($text, $start, self::QUOTE_LENGTH)) . ($start + self::QUOTE_LENGTH < mb_strlen($text) ? '…' : '');
    }

    /** Aliased document of the label (field-mapping-v3). */
    public function documentAt(string $alias): ?array
    {
        return $this->lines->document($alias);
    }

    /** Shortest quote (letters and digits only) that may be matched without spaces. */
    public const COMPACT_MIN_LENGTH = 12;

    /** Page holding the needle: the cited page first, then every page of the file. */
    private function find(string $file, ?int $page, string $needle, callable $form): ?int
    {
        $pages = $this->pages[$file] ?? [];
        if ($page !== null && isset($pages[$page]) && str_contains($form($pages[$page]), $needle)) return $page;
        foreach ($pages as $number => $text) if (str_contains($form($text), $needle)) return $number;
        return null;
    }

    /** Page where every « | »-separated cell of the quote occurs in order; the first cell must hold three letters or digits. */
    private function findCells(string $file, ?int $page, string $quote): ?int
    {
        $cells = array_values(array_filter(array_map(static fn(string $cell): string => trim(self::normalize($cell), " .,;:"), explode('|', $quote)), static fn(string $cell): bool => $cell !== ''));
        if (count($cells) < 2 || mb_strlen(self::compact($cells[0])) < 3) return null;
        $pages = $this->pages[$file] ?? [];
        if ($page !== null && isset($pages[$page])) $pages = [$page => $pages[$page]] + $pages;
        foreach ($pages as $number => $text) {
            $offset = 0;
            foreach ($cells as $cell) {
                $position = mb_strpos($text, $cell, $offset);
                if ($position === false) continue 2;
                $offset = $position + mb_strlen($cell);
            }
            return $number;
        }
        return null;
    }

    /** Letters and digits only. */
    public static function compact(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? $text;
    }

    public static function valueInQuote(string $value, string $quote, string $type = 'string'): bool
    {
        if ($type === 'boolean') return true;
        $normalizedValue = self::normalize($value);
        $normalizedQuote = self::normalize($quote);
        if ($normalizedValue === '' || str_contains($normalizedQuote, $normalizedValue)) return true;
        // OCR often splits identifiers ("39857505/ 26/00") and documents quote numbers («13» февраля); compare letters and digits only.
        $compact = static fn(string $text): string => preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? $text;
        if (mb_strlen($compact($normalizedValue)) >= 3 && str_contains($compact($normalizedQuote), $compact($normalizedValue))) return true;
        if (in_array($type, ['decimal', 'integer'], true)) {
            $number = self::number($value);
            if ($number === null) return false;
            preg_match_all('/\d[\d\s\x{00A0}\x{202F}]*(?:[.,]\d+)*/u', $quote, $matches);
            foreach ($matches[0] as $token) if (self::number($token) === $number) return true;
        }
        return false;
    }

    /** "33 920,00", "33920.00", "1,234.50" -> float; null when not a number. */
    public static function number(string $text): ?float
    {
        $text = preg_replace('/[^\d.,]/u', '', $text) ?? '';
        if ($text === '' || !preg_match('/\d/', $text)) return null;
        if (str_contains($text, '.') && str_contains($text, ',')) $text = str_replace(',', '', $text);
        elseif (str_contains($text, ',')) $text = str_replace(',', '.', $text);
        if (substr_count($text, '.') > 1) $text = str_replace('.', '', $text);
        return is_numeric($text) ? (float) $text : null;
    }

    /** Cyrillic letters with a Latin twin (lower case), compared as the Latin letter. */
    private const HOMOGLYPHS = ['а' => 'a', 'в' => 'b', 'е' => 'e', 'ё' => 'e', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'у' => 'y', 'х' => 'x', 'і' => 'i'];

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace(['«', '»', '“', '”', '„', '‟', '″', '’', '‘', '`'], ['"', '"', '"', '"', '"', '"', '"', "'", "'", "'"], $text);
        $text = str_replace(['–', '—', '−', '‐', '‑'], '-', $text);
        $text = str_replace(['\\(', '\\)', '\\%', '\\'], ['', '', '%', ''], $text);
        $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $text) ?? $text;
        // Line breaks inside OCR table cells come as <br>; tags are layout, not text.
        $text = preg_replace('/<\/?[a-z][a-z0-9]*\b[^>]*>/u', ' ', $text) ?? $text;
        $text = preg_replace('/[|#*_]+/u', ' ', $text) ?? $text;
        // Latin and Cyrillic look-alike letters are one letter: OCR mixes them («Рейс 8217Oрын» with a Latin O).
        $text = strtr($text, self::HOMOGLYPHS);
        return trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text) ?? $text);
    }

    private static function result(bool $verified, ?string $reason, ?string $documentCode, ?string $fileName, ?int $page, bool $pageCorrected = false): array
    {
        return compact('verified', 'reason', 'documentCode', 'fileName', 'page', 'pageCorrected');
    }
}
