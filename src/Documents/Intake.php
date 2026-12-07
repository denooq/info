<?php
declare(strict_types=1);

namespace Customs\Documents;

use Customs\Domain\Classifiers;
use Customs\FieldMapping\DraftFiller;

/**
 * Logical documents of a session: a block is one document inside an uploaded file (file + page range + kind).
 * A single-document file is one block over all its pages; a bundle PDF is split into several blocks.
 * Blocks of an already classified file never change on a later run; see docs/declaration-field-mapping.md.
 */
final class Intake
{
    public const ORIGIN_AUTO = 'auto';
    public const ORIGIN_USER = 'user';

    public static function empty(): array
    {
        return ['blocks' => [], 'pending' => false, 'classifiedFiles' => [], 'error' => null];
    }

    public static function of(array $state): array
    {
        return array_replace(self::empty(), $state['intake'] ?? []);
    }

    public static function blockId(string $fileId, int $fromPage, int $toPage): string
    {
        return 'blk-' . substr(hash('sha256', $fileId . '|' . $fromPage . '|' . $toPage), 0, 24);
    }

    /** A file attached with a kind chosen by the user: one active block over the whole file, never auto-classified. */
    public static function withUserBlock(array $state, string $fileId, string $code): array
    {
        $file = $state['documents'][$fileId];
        $intake = self::of($state);
        $intake = self::forget($intake, [$fileId]);
        $block = self::block($fileId, 1, max(1, (int) $file['pages']), $code, self::ORIGIN_USER, 'active');
        $intake['blocks'][$block['id']] = $block;
        $intake['classifiedFiles'][] = $fileId;
        $state['intake'] = $intake;
        return $state;
    }

    /**
     * Stores the model's split of one file. Segments are already validated ranges; a null code or a page outside
     * every segment becomes an ignored block, so the document is neither listed nor used for mapping.
     *
     * @param list<array{fromPage: int, toPage: int, code: ?string}> $segments
     */
    public static function withClassification(array $state, string $fileId, array $segments): array
    {
        $pages = max(1, (int) $state['documents'][$fileId]['pages']);
        usort($segments, static fn(array $a, array $b): int => $a['fromPage'] <=> $b['fromPage']);
        $intake = self::forget(self::of($state), [$fileId]);
        $next = 1;
        $add = static function (int $from, int $to, ?string $code) use (&$intake, $fileId): void {
            $block = self::block($fileId, $from, $to, $code, self::ORIGIN_AUTO, $code === null ? 'ignored' : 'active');
            $intake['blocks'][$block['id']] = $block;
        };
        foreach ($segments as $segment) {
            if ($segment['fromPage'] > $next) $add($next, $segment['fromPage'] - 1, null);
            $add($segment['fromPage'], $segment['toPage'], $segment['code']);
            $next = $segment['toPage'] + 1;
        }
        if ($next <= $pages) $add($next, $pages, null);
        $intake['classifiedFiles'][] = $fileId;
        $state['intake'] = $intake;
        return $state;
    }

    /** Active blocks in upload order, then by first page. */
    public static function activeBlocks(array $state): array
    {
        $order = array_flip(array_keys($state['documents'] ?? []));
        $blocks = array_values(array_filter(self::of($state)['blocks'], static fn(array $block): bool => $block['status'] === 'active' && isset($order[$block['fileId']])));
        usort($blocks, static fn(array $a, array $b): int => [$order[$a['fileId']], $a['fromPage']] <=> [$order[$b['fileId']], $b['fromPage']]);
        return $blocks;
    }

    /** Recognised or failed files that still need the model to split and classify them. */
    public static function unclassifiedFiles(array $state): array
    {
        $classified = self::of($state)['classifiedFiles'];
        return array_values(array_filter(array_keys($state['documents'] ?? []), static fn(string $id): bool => !in_array($id, $classified, true)));
    }

    /** Source label: the file name, plus the page range when the block is only a part of the file. */
    public static function label(array $file, array $block): string
    {
        $whole = $block['fromPage'] === 1 && $block['toPage'] >= max(1, (int) ($file['pages'] ?? 1));
        if ($whole) return (string) $file['name'];
        $pages = $block['fromPage'] === $block['toPage'] ? (string) $block['fromPage'] : $block['fromPage'] . '–' . $block['toPage'];
        return $file['name'] . ', стр. ' . $pages;
    }

    /**
     * Removes one listed document. The other documents of the same file stay; the caller deletes the file when the
     * returned id is not null (no active block left in it).
     *
     * @return array{0: array, 1: ?string}
     */
    public static function removeBlock(array $state, string $blockId): array
    {
        $intake = self::of($state);
        $block = $intake['blocks'][$blockId] ?? null;
        if ($block === null || $block['status'] !== 'active') throw new \Customs\Http\ApiError('INTAKE_BLOCK_UNKNOWN', 'Документ не найден.', 404);
        unset($intake['blocks'][$blockId]);
        $intake['pending'] = true;
        $state['intake'] = $intake;
        $recordId = DraftFiller::PREFIX . 'doc-' . $blockId;
        $state['draft']['documents'] = array_values(array_filter($state['draft']['documents'] ?? [], static fn(array $row): bool => $row['id'] !== $recordId));
        foreach (array_keys($state['draft']['fieldStates'] ?? []) as $address) if (str_starts_with($address, 'document/' . $recordId . '/')) unset($state['draft']['fieldStates'][$address]);
        $left = array_filter($intake['blocks'], static fn(array $other): bool => $other['fileId'] === $block['fileId'] && $other['status'] === 'active');
        return [$state, $left === [] ? $block['fileId'] : null];
    }

    /** Drops blocks and the classification of deleted files. */
    public static function forgetFiles(array $state, array $fileIds): array
    {
        if (!isset($state['intake'])) return $state;
        $state['intake'] = self::forget(self::of($state), $fileIds);
        return $state;
    }

    public static function markPending(array $state): array
    {
        $intake = self::of($state);
        $intake['pending'] = true;
        $state['intake'] = $intake;
        return $state;
    }

    /** Block ids of the given files: evidence and candidates of a file reference its blocks. */
    public static function blockIdsOf(array $state, array $fileIds): array
    {
        return array_keys(array_filter(self::of($state)['blocks'], static fn(array $block): bool => in_array($block['fileId'], $fileIds, true)));
    }

    /** Graph 44 record id of a block, as written by DraftFiller. */
    public static function recordId(string $blockId): string
    {
        return DraftFiller::PREFIX . 'doc-' . $blockId;
    }

    private static function forget(array $intake, array $fileIds): array
    {
        $intake['blocks'] = array_filter($intake['blocks'], static fn(array $block): bool => !in_array($block['fileId'], $fileIds, true));
        $intake['classifiedFiles'] = array_values(array_diff($intake['classifiedFiles'], $fileIds));
        return $intake;
    }

    private static function block(string $fileId, int $from, int $to, ?string $code, string $origin, string $status): array
    {
        return ['id' => self::blockId($fileId, $from, $to), 'fileId' => $fileId, 'fromPage' => $from, 'toPage' => $to, 'code' => $code, 'classifierVersion' => $code === null ? null : (new Classifiers())->version(), 'origin' => $origin, 'status' => $status];
    }
}
