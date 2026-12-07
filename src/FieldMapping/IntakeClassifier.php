<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Domain\Classifiers;

/**
 * Splits newly uploaded files into logical documents and picks a document kind code for each one.
 * One short request: the beginning of every page of the new files plus the kind classifier. The reply is
 * validated; an unusable answer for a file leaves the whole file ignored (Intake::withClassification with no segments).
 */
final class IntakeClassifier
{
    public const PROMPT_VERSION = 'document-intake-v1';
    public const PAGE_CHARS = 1500;
    private const PROMPT = __DIR__ . '/../../resources/prompts/document-intake.v1.txt';

    public function __construct(private readonly ?MappingProvider $provider = null) {}

    public function system(): string
    {
        return (string) file_get_contents(self::PROMPT);
    }

    /**
     * @param list<array{fileId: string, fileName: string, pageCount: int, pages: list<array{page: int, text: string}>}> $files
     */
    public function user(array $files): string
    {
        $payload = ['files' => [], 'kinds' => self::kinds()];
        foreach (array_values($files) as $index => $file) {
            $payload['files'][] = [
                'file' => self::alias($index),
                'fileName' => $file['fileName'],
                'pageCount' => $file['pageCount'],
                'pages' => array_map(static fn(array $page): array => ['page' => $page['page'], 'text' => self::head($page['text'])], $file['pages']),
            ];
        }
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Asks the provider and returns validated segments per file id. Files with no text are not sent and get no segments.
     *
     * @return array{segments: array<string, list<array{fromPage: int, toPage: int, code: ?string}>>, usage: array, model: ?string}
     */
    public function classify(array $files): array
    {
        $result = ['segments' => [], 'usage' => [], 'model' => null];
        $sendable = [];
        foreach ($files as $file) {
            $result['segments'][$file['fileId']] = [];
            if (array_filter($file['pages'], static fn(array $page): bool => trim($page['text']) !== '') !== []) $sendable[] = $file;
        }
        if ($sendable === [] || $this->provider === null) return $result;
        $reply = $this->provider->complete($this->system(), $this->user($sendable));
        $result['segments'] = array_replace($result['segments'], $this->parse($reply['json'], $sendable));
        $result['usage'] = $reply['usage'];
        $result['model'] = $reply['model'];
        return $result;
    }

    /**
     * Validates the model's split. Unknown or unavailable codes become null (ignored document); a file whose ranges
     * overlap or leave its page bounds gets no segments at all.
     *
     * @return array<string, list<array{fromPage: int, toPage: int, code: ?string}>>
     */
    public function parse(array $json, array $files): array
    {
        $byAlias = [];
        foreach (array_values($files) as $index => $file) $byAlias[self::alias($index)] = $file;
        $segments = array_fill_keys(array_column($files, 'fileId'), []);
        $invalid = [];
        $catalog = new Classifiers();
        foreach (is_array($json['documents'] ?? null) ? $json['documents'] : [] as $item) {
            $file = is_array($item) && is_string($item['file'] ?? null) ? ($byAlias[$item['file']] ?? null) : null;
            if ($file === null) continue;
            $from = $item['fromPage'] ?? null;
            $to = $item['toPage'] ?? null;
            if (!is_int($from) || !is_int($to) || $from < 1 || $to < $from || $to > $file['pageCount']) { $invalid[$file['fileId']] = true; continue; }
            $code = is_string($item['code'] ?? null) ? trim($item['code']) : null;
            $kind = $code === null || $code === '' ? null : $catalog->document($code);
            $segments[$file['fileId']][] = ['fromPage' => $from, 'toPage' => $to, 'code' => $kind !== null && $kind['selectable'] ? $kind['code'] : null];
        }
        foreach ($segments as $fileId => $list) {
            usort($list, static fn(array $a, array $b): int => $a['fromPage'] <=> $b['fromPage']);
            for ($i = 1; $i < count($list); $i++) if ($list[$i]['fromPage'] <= $list[$i - 1]['toPage']) $invalid[$fileId] = true;
            $segments[$fileId] = isset($invalid[$fileId]) ? [] : $list;
        }
        return $segments;
    }

    /** Selectable kinds of the classifier, code and current name only. */
    public static function kinds(): array
    {
        $kinds = [];
        $catalog = new Classifiers();
        foreach ($catalog->data()['documents'] as $row) {
            $kind = $catalog->document($row['code']);
            if ($kind !== null && $kind['selectable']) $kinds[] = ['code' => $kind['code'], 'name' => $kind['name']];
        }
        return $kinds;
    }

    public static function head(string $text): string
    {
        $text = MappingRequestBuilder::cleanText($text);
        return mb_strlen($text) > self::PAGE_CHARS ? mb_substr($text, 0, self::PAGE_CHARS) : $text;
    }

    private static function alias(int $index): string
    {
        return 'F' . ($index + 1);
    }
}
