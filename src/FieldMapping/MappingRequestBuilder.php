<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

/**
 * Builds the single model request: full text of every recognized document plus the target field list.
 * Priorities are deliberately not sent; the backend applies them (PrioritySelector).
 */
final class MappingRequestBuilder
{
    public const PROMPT_VERSION = 'field-mapping-v1';
    private const PROMPT = __DIR__ . '/../../resources/prompts/field-mapping.v1.txt';

    /** Request groups used when the whole set does not fit the context limit. */
    public const GROUPS = ['declaration', 'parties', 'goods'];

    public function system(): string
    {
        return (string) file_get_contents(self::PROMPT);
    }

    /**
     * @param list<array> $targets FieldCatalog::targets() (possibly filtered by group)
     * @param list<string> $tasks subset of goodsLines, documentRecords, candidates
     */
    public function user(array $ocr, array $targets, array $tasks = ['goodsLines', 'documentRecords', 'candidates']): string
    {
        $payload = [
            'tasks' => array_values($tasks),
            'documents' => $this->documents($ocr),
            'fields' => array_map(static fn(array $target): array => [
                'graphId' => $target['graphId'],
                'graph' => $target['graphTitle'],
                'field' => $target['field'],
                'label' => $target['label'],
                'type' => $target['type'],
                'scope' => $target['scope'],
            ], array_values($targets)),
        ];
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Recognized documents with page text; image placeholders carry no information and are dropped. */
    public function documents(array $ocr): array
    {
        $documents = [];
        foreach ($ocr['documents'] ?? [] as $document) {
            if (($document['status'] ?? null) !== 'recognized' || ($document['pages'] ?? []) === []) continue;
            $documents[] = [
                'documentCode' => $document['documentCode'],
                'documentName' => $document['documentName'],
                'fileName' => $document['fileName'],
                'pages' => array_map(static fn(array $page): array => ['page' => $page['page'], 'text' => self::cleanText($page['text'])], $document['pages']),
            ];
        }
        return $documents;
    }

    public static function cleanText(string $text): string
    {
        return trim(preg_replace('/!\[[^\]]*\]\([^)]*\)\s*/u', '', $text) ?? $text);
    }

    /** Group of a target for split requests. */
    public static function group(array $target): string
    {
        if ($target['scope'] === 'goods') return 'goods';
        return $target['entityRole'] !== null && str_starts_with($target['field'], 'party.') ? 'parties' : 'declaration';
    }

    /** Tasks that belong to a request group: goods lines travel with goods, document records with declaration. */
    public static function groupTasks(string $group): array
    {
        return match ($group) {
            'goods' => ['goodsLines', 'candidates'],
            'declaration' => ['documentRecords', 'candidates'],
            default => ['candidates'],
        };
    }
}
