<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Config;
use Customs\Documents\Intake;
use Customs\Domain\Classifiers;
use Customs\Http\ApiError;

/**
 * Builds ocr.json: one entry per active document block (a whole file or a page range of a bundle) with the block's
 * kind code and the full text of its pages, numbered as in the file. Ignored blocks and unclassified files are left out.
 * Reads the per-chunk OCR caches written by Customs\AI\Ocr; never calls a provider.
 */
final class OcrAssembler
{
    public const FILE = 'ocr.json';
    public const VERSION = 'ocr-v1';

    public function __construct(private readonly Config $config) {}

    public function assemble(array $state, string $directory): array
    {
        $classifiers = new Classifiers();
        $documents = [];
        $files = [];
        foreach (Intake::activeBlocks($state) as $block) {
            $document = $state['documents'][$block['fileId']];
            $files[$document['id']] ??= $this->filePages($document, $directory);
            $kind = $classifiers->document((string) $block['code']);
            $documents[] = [
                'documentId' => $block['id'],
                'fileId' => $document['id'],
                'documentCode' => $block['code'],
                'documentName' => $kind['name'] ?? null,
                'fileName' => Intake::label($document, $block),
                'fromPage' => $block['fromPage'],
                'toPage' => $block['toPage'],
                'status' => $this->status($document),
                'error' => $this->safeError($document),
                'provider' => $files[$document['id']]['provider'],
                'model' => $files[$document['id']]['model'],
                'pages' => array_values(array_filter($files[$document['id']]['pages'], static fn(array $page): bool => $page['page'] >= $block['fromPage'] && $page['page'] <= $block['toPage'])),
            ];
        }
        return ['version' => self::VERSION, 'documents' => $documents];
    }

    /**
     * Recognized pages of one uploaded file from its OCR caches, in page order.
     *
     * @return array{provider: ?string, model: ?string, pages: list<array{page: int, text: string, needsReview: bool}>}
     */
    public function filePages(array $document, string $directory): array
    {
        $result = ['provider' => null, 'model' => null, 'pages' => []];
        foreach ($this->caches($document, $directory) as $cache) {
            $result['provider'] ??= $cache['ocrProvider'] ?? (($cache['result']['kind'] ?? null) === 'spreadsheet' ? 'programmatic-xlsx' : 'mistral');
            $result['model'] ??= $cache['result']['model'] ?? $cache['ocrModel'] ?? null;
            foreach ($this->pages($cache['result']) as $page) $result['pages'][$page['page']] = $page;
        }
        ksort($result['pages']);
        $result['pages'] = array_values($result['pages']);
        return $result;
    }

    public function write(array $state, string $directory): array
    {
        $ocr = $this->assemble($state, $directory);
        self::writeJson($directory . '/' . self::FILE, $ocr);
        return $ocr;
    }

    public static function read(string $directory): ?array
    {
        $path = $directory . '/' . self::FILE;
        if (!is_file($path)) return null;
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function writeJson(string $path, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new ApiError('STORAGE_ERROR', 'Не удалось сохранить результат.', 503);
        }
        @chmod($path, 0600);
    }

    private function status(array $document): string
    {
        return match ($document['status'] ?? null) {
            'recognized' => 'recognized',
            'error' => 'failed',
            'recognizing' => 'recognizing',
            default => 'pending',
        };
    }

    private function safeError(array $document): ?array
    {
        $error = $document['error'] ?? null;
        if (!is_array($error)) return null;
        return array_intersect_key($error, array_flip(['code', 'message']));
    }

    private function caches(array $document, string $directory): array
    {
        $caches = [];
        foreach (glob($directory . '/ocr/' . $document['id'] . '-*.json') ?: [] as $path) {
            $cache = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (($cache['sourceHash'] ?? null) !== $document['hash']) continue;
            $kind = $cache['result']['kind'] ?? null;
            if ($kind !== 'spreadsheet' && ($cache['ocrModel'] ?? null) !== $this->config->get('ocr_model')) continue;
            $caches[] = $cache;
        }
        return $caches;
    }

    /** @return list<array{page: int, text: string, needsReview: bool}> */
    private function pages(array $result): array
    {
        if (($result['kind'] ?? null) === 'spreadsheet') {
            $pages = [];
            foreach ($result['sheets'] ?? [] as $index => $sheet) {
                $text = $this->sheetText($sheet);
                $pages[] = ['page' => $index + 1, 'text' => $text, 'needsReview' => trim($text) === ''];
            }
            return $pages;
        }
        $raw = [];
        foreach ($result['raw']['pages'] ?? [] as $page) if (is_int($page['index'] ?? null)) $raw[$page['index'] + 1] = $page;
        $pages = [];
        foreach ($result['pages'] ?? [] as $page) {
            $number = (int) $page['page'];
            $text = isset($raw[$number]) ? $this->pageText($raw[$number]) : implode("\n\n", array_column($page['blocks'] ?? [], 'text'));
            $pages[] = ['page' => $number, 'text' => $text, 'needsReview' => trim($text) === ''];
        }
        return $pages;
    }

    /** Markdown with table placeholders replaced by readable rows "cell | cell". */
    private function pageText(array $page): string
    {
        $text = (string) ($page['markdown'] ?? '');
        foreach ($page['tables'] ?? [] as $index => $table) {
            $id = (string) ($table['id'] ?? 'table-' . ($index + 1));
            $rows = self::tableText((string) ($table['content'] ?? ''));
            $placeholder = '[' . $id . '](' . $id . ')';
            $text = str_contains($text, $placeholder) ? str_replace($placeholder, $rows, $text) : rtrim($text) . "\n\n" . $rows;
        }
        return trim($text);
    }

    public static function tableText(string $html): string
    {
        if (trim($html) === '') return '';
        if (!str_contains(strtolower($html), '<t')) return trim($html);
        $document = new \DOMDocument('1.0', 'UTF-8');
        if (!@$document->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return trim(strip_tags($html));
        }
        $xpath = new \DOMXPath($document);
        $lines = [];
        foreach ($xpath->query('//tr') ?: [] as $row) {
            $cells = [];
            foreach ($xpath->query('./th|./td', $row) ?: [] as $cell) {
                $cells[] = trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $cell->textContent) ?? '');
            }
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }
        return implode("\n", $lines);
    }

    private function sheetText(array $sheet): string
    {
        $rows = [];
        foreach ($sheet['cells'] ?? [] as $address => $cell) {
            if (!preg_match('/^([A-Z]+)(\d+)$/', (string) $address, $match) || $cell['value'] === null) continue;
            $rows[(int) $match[2]][$match[1]] = (string) $cell['value'];
        }
        ksort($rows);
        $lines = ['# ' . ($sheet['name'] ?? 'Sheet')];
        foreach ($rows as $number => $cells) {
            uksort($cells, static fn(string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
            $lines[] = $number . ': | ' . implode(' | ', $cells) . ' |';
        }
        return implode("\n", $lines);
    }
}
