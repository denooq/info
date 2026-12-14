<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

/**
 * Numbered lines of the recognized documents (prompt field-mapping-v3). Documents get aliases d1…dN in OCR order,
 * every non-empty line of a cleaned page gets L1…Ln. The request and the verification use this one function, so a
 * label «d2.p1.L14» names the same text on both sides.
 */
final class DocumentLines
{
    /** @var array<string, array> alias => ocr document */
    private array $documents = [];
    /** @var array<string, string> normalized fileName => alias */
    private array $aliases = [];

    public function __construct(array $ocr)
    {
        $number = 0;
        foreach ($ocr['documents'] ?? [] as $document) {
            if (($document['status'] ?? null) !== 'recognized' || ($document['pages'] ?? []) === []) continue;
            $alias = 'd' . ++$number;
            $this->documents[$alias] = $document;
            $this->aliases[QuoteVerifier::normalize((string) $document['fileName'])] = $alias;
        }
    }

    /** @return array<string, array> alias => ocr document */
    public function documents(): array
    {
        return $this->documents;
    }

    public function document(string $alias): ?array
    {
        return $this->documents[strtolower($alias)] ?? null;
    }

    public function alias(string $fileName): ?string
    {
        return $this->aliases[QuoteVerifier::normalize($fileName)] ?? null;
    }

    /** Non-empty lines of a page after image placeholders are dropped; index 1 is L1. @return array<int, string> */
    public static function lines(string $text): array
    {
        $lines = [];
        $number = 0;
        foreach (preg_split('/\R/u', MappingRequestBuilder::cleanText($text)) ?: [] as $line) {
            if (trim($line) === '') continue;
            $lines[++$number] = rtrim($line);
        }
        return $lines;
    }

    /** Page text as sent to the model: every line prefixed with its label number. */
    public static function numbered(string $text): string
    {
        $result = [];
        foreach (self::lines($text) as $number => $line) $result[] = 'L' . $number . ' ' . $line;
        return implode("\n", $result);
    }

    /** @return array<int, string>|null lines of a page of the aliased document */
    public function page(string $alias, int $page): ?array
    {
        foreach ($this->document($alias)['pages'] ?? [] as $item) if ((int) $item['page'] === $page) return self::lines((string) $item['text']);
        return null;
    }

    /**
     * Parses «d2.p1.L14» or a range «d2.p1.L7-L8» (also «L7-8»).
     * @return array{document: string, page: int, from: int, to: int}|null
     */
    public static function parse(mixed $label): ?array
    {
        if (!is_string($label)) return null;
        if (!preg_match('/^\s*(d\d+)\s*\.\s*p(\d+)\s*\.\s*L(\d+)(?:\s*-\s*L?(\d+))?\s*$/iD', $label, $match)) return null;
        $from = (int) $match[3];
        $to = isset($match[4]) && $match[4] !== '' ? (int) $match[4] : $from;
        if ((int) $match[2] < 1 || $from < 1 || $to < $from) return null;
        return ['document' => strtolower($match[1]), 'page' => (int) $match[2], 'from' => $from, 'to' => $to];
    }

    public static function label(array $at): string
    {
        return $at['document'] . '.p' . $at['page'] . '.L' . $at['from'] . ($at['to'] !== $at['from'] ? '-L' . $at['to'] : '');
    }
}
