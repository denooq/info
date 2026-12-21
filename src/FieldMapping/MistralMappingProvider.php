<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\AI\MistralClient;
use Customs\Config;
use Customs\Http\ApiError;

/** Mistral chat completions in JSON mode, without JSON Schema (schemas caused provider error 3051). */
final class MistralMappingProvider implements MappingProvider
{
    public const MAX_TOKENS = 32000;

    public function __construct(private readonly Config $config, private readonly MistralClient $client, private readonly ?string $modelOverride = null) {}

    /** The same provider with another model: the graph 33 code pick uses the fast `tnved_model`. */
    public static function forModel(Config $config, MistralClient $client, string $model): MappingProvider
    {
        return new self($config, $client, $model);
    }

    public static function fromConfig(Config $config, MistralClient $client): MappingProvider
    {
        return match ($config->get('mapping_provider')) {
            'mistral' => new self($config, $client),
        };
    }

    public function name(): string { return 'mistral'; }

    public function model(): string { return $this->modelOverride ?? (string) $this->config->get('field_mapping_model'); }

    public function complete(string $system, string $user): array
    {
        $details = ['provider' => $this->name(), 'model' => $this->model(), 'requestBytes' => strlen($system) + strlen($user)];
        try {
            $response = $this->client->chatJson($this->model(), $system, $user, self::MAX_TOKENS, $this->config->fieldMappingTimeout());
        } catch (ApiError $error) {
            throw new ApiError($error->errorCode, $error->getMessage(), $error->status, [...$error->details, ...$details]);
        }
        $choice = $response['choices'][0] ?? null;
        $content = self::text($choice['message']['content'] ?? null);
        if (($choice['finish_reason'] ?? null) === 'length') {
            throw new ApiError('INVALID_MODEL_RESPONSE', 'Ответ модели обрезан по лимиту токенов.', 502, [...$details, 'reason' => 'truncated']);
        }
        if (!is_string($content)) {
            throw new ApiError('INVALID_MODEL_RESPONSE', 'Модель не вернула ответ.', 502, [...$details, 'reason' => 'empty']);
        }
        $json = json_decode(self::stripFence($content), true, 512);
        if (!is_array($json) || array_is_list($json)) {
            throw new ApiError('INVALID_MODEL_RESPONSE', 'Модель вернула невалидный JSON.', 502, [...$details, 'reason' => 'invalid_json']);
        }
        return ['json' => $json, 'usage' => is_array($response['usage'] ?? null) ? $response['usage'] : [], 'model' => (string) ($response['model'] ?? $this->model())];
    }

    /** Reasoning models return a list of chunks (thinking, text); only text chunks are the answer. */
    private static function text(mixed $content): ?string
    {
        if (is_string($content)) return $content;
        if (!is_array($content)) return null;
        $text = '';
        foreach ($content as $chunk) if (is_array($chunk) && ($chunk['type'] ?? null) === 'text' && is_string($chunk['text'] ?? null)) $text .= $chunk['text'];
        return $text === '' ? null : $text;
    }

    private static function stripFence(string $content): string
    {
        $content = trim($content);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $content, $match)) return $match[1];
        return $content;
    }
}
