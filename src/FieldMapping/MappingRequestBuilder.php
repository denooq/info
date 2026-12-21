<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Domain\Registry;

/**
 * Builds the single model request: full text of every recognized document plus the target field list.
 * Priorities are deliberately not sent; the backend applies them (PrioritySelector).
 */
final class MappingRequestBuilder
{
    public const PROMPT_VERSION = 'field-mapping-v7';
    public const PROMPT = __DIR__ . '/../../resources/prompts/field-mapping.v7.txt';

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
        $catalogs = Registry::resource('catalogs');
        $used = [];
        $fields = array_map(static function (array $target) use ($catalogs, &$used): array {
            $field = [
                'graphId' => $target['graphId'],
                'graph' => $target['graphTitle'],
                'field' => $target['field'],
                'label' => $target['label'],
                'type' => $target['type'],
                // A shipment total bound to a goods graph (graph 35 gross by waybill) has no goods line.
                'scope' => $target['scope'] === 'goods' && $target['fieldScope'] !== 'goods' ? 'declaration' : $target['scope'],
            ];
            $catalog = $catalogs['fieldCatalogs'][$target['field']] ?? null;
            if ($catalog !== null) { $field['catalog'] = $catalog; $used[$catalog] = true; }
            return $field;
        }, array_values($targets));
        $payload = [
            'tasks' => array_values($tasks),
            'documents' => $this->documents($ocr),
            'fields' => $fields,
            'catalogs' => (object) self::catalogs($catalogs, array_keys($used)),
        ];
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Complete lists of up to 100 entries sent with the request (code and name of each entry). Countries,
     * currencies and customs offices are large and follow the coding rule of the prompt (ISO codes).
     */
    public const SENT_CATALOGS = ['transportModes', 'deliveryTerms', 'goodsLocations', 'containerFlags', 'units', 'nomenclatureUnits', 'registrationCountries'];
    public const MAX_SENT_ENTRIES = 100;

    public static function catalogs(array $catalogs, array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            $list = $catalogs['lists'][$name] ?? [];
            // Registration countries: only the special values (00 unknown, 99 different countries); the rest are ISO codes.
            if ($name === 'registrationCountries') $list = array_values(array_filter($list, static fn(array $entry): bool => preg_match('/^[A-Z]{2}$/', (string) $entry['code']) !== 1));
            if ($list === [] || count($list) > self::MAX_SENT_ENTRIES || !in_array($name, self::SENT_CATALOGS, true)) continue;
            $result[$name] = array_map(static fn(array $entry): array => ['code' => $entry['code'], 'name' => $entry['label']], $list);
        }
        return $result;
    }

    /**
     * Recognized documents under their aliases with numbered page lines: the model answers with a label
     * «d2.p1.L14» instead of copying a quote. Image placeholders carry no information and are dropped.
     */
    public function documents(array $ocr): array
    {
        $documents = [];
        foreach ((new DocumentLines($ocr))->documents() as $alias => $document) {
            $documents[] = [
                'id' => $alias,
                'documentCode' => $document['documentCode'],
                'documentName' => $document['documentName'],
                'fileName' => $document['fileName'],
                'pages' => array_map(static fn(array $page): array => ['page' => $page['page'], 'lines' => DocumentLines::numbered((string) $page['text'])], $document['pages']),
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
