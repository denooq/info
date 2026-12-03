<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

/** AI model that maps document text to declaration fields. Selected by the `mapping_provider` config key. */
interface MappingProvider
{
    public function name(): string;

    public function model(): string;

    /**
     * @return array{json: array, usage: array, model: string}
     * @throws \Customs\Http\ApiError with a safe code (never the request or response text)
     */
    public function complete(string $system, string $user): array;
}
