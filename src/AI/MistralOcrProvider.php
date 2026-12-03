<?php
declare(strict_types=1);

namespace Customs\AI;

use Customs\Config;

/** Mistral OCR: parallel requests per page range through MistralClient (curl_multi in production). */
final class MistralOcrProvider implements OcrProvider
{
    public function __construct(private readonly Config $config, private readonly MistralClient $client) {}

    public static function fromConfig(Config $config, MistralClient $client): OcrProvider
    {
        return match ($config->get('ocr_provider')) {
            'mistral' => new self($config, $client),
        };
    }

    public function name(): string { return 'mistral'; }

    public function model(): string { return (string) $this->config->get('ocr_model'); }

    public function recognizeBatch(array $requests, string $directory, callable $complete): void
    {
        $this->client->ocrBatch($requests, $directory, $complete);
    }
}
