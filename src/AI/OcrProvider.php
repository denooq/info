<?php
declare(strict_types=1);

namespace Customs\AI;

/** Recognizes page ranges of uploaded files. Implementations are selected by the `ocr_provider` config key. */
interface OcrProvider
{
    public function name(): string;

    public function model(): string;

    /**
     * @param array<string, array{path: string, mime: string, pages: list<int>}> $requests zero-based page indexes per request id
     * @param callable(string, ?array, ?\Throwable): void $complete receives the raw provider response with `pages[].markdown`
     */
    public function recognizeBatch(array $requests, string $directory, callable $complete): void;
}
