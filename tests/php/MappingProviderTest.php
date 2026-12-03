<?php
declare(strict_types=1);

use Customs\AI\MistralClient;
use Customs\Config;
use Customs\FieldMapping\MistralMappingProvider;
use Customs\Http\ApiError;

function mappingProviderWith(Closure $transport): MistralMappingProvider
{
    $config = new Config(['mistral_api_key' => 'test-placeholder']);
    return new MistralMappingProvider($config, new MistralClient($config, $transport));
}

function chatReply(string $content, string $finish = 'stop'): array
{
    return ['status' => 200, 'body' => json_encode(['model' => 'mistral-large-2411', 'choices' => [['message' => ['content' => $content], 'finish_reason' => $finish]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20]])];
}

function providerError(Closure $action): ApiError
{
    try { $action(); } catch (ApiError $error) { return $error; }
    throw new RuntimeException('Expected ApiError');
}

test('Mistral mapping provider sends JSON mode without schema to the configured model and returns parsed JSON', function (): void {
    $sent = null;
    $provider = mappingProviderWith(function (string $url, array $body) use (&$sent): array { $sent = [$url, $body]; return chatReply("```json\n{\"candidates\": []}\n```"); });
    $result = $provider->complete('SYSTEM', 'USER DOCUMENT TEXT');
    same('https://api.mistral.ai/v1/chat/completions', $sent[0]);
    same('mistral-large-latest', $sent[1]['model']);
    same(['type' => 'json_object'], $sent[1]['response_format']);
    same(0, $sent[1]['temperature']);
    same(['candidates' => []], $result['json']);
    same('mistral-large-2411', $result['model']);
    same(100, $result['usage']['prompt_tokens']);
    same(['mistral', 'mistral-large-latest'], [$provider->name(), $provider->model()]);
});

test('Mistral mapping provider maps HTTP, transport, truncation and invalid JSON to safe errors without document text', function (): void {
    $cases = [
        'MISTRAL_REQUEST' => fn() => ['status' => 400, 'body' => json_encode(['message' => 'bad request', 'type' => 'invalid_request_error', 'code' => '3000'])],
        'MISTRAL_TEMPORARY' => fn() => ['status' => 503, 'body' => '{}'],
        'MISTRAL_RATE_LIMIT' => fn() => ['status' => 429, 'body' => '{}'],
        'NETWORK_ERROR' => fn() => throw new ApiError('NETWORK_ERROR', 'Нет ответа Mistral.', 502, ['transportCode' => 'timeout']),
        'INVALID_MODEL_RESPONSE' => fn() => chatReply('not json at all SECRET-DOC-LINE'),
    ];
    foreach ($cases as $code => $reply) {
        $error = providerError(fn() => mappingProviderWith(fn(string $url, array $body): array => $reply())->complete('S', 'SECRET-DOC-LINE'));
        same($code, $error->errorCode);
        truth(!str_contains(json_encode([$error->getMessage(), $error->details], JSON_UNESCAPED_UNICODE), 'SECRET-DOC-LINE'), 'No document text in ' . $code);
        if ($code !== 'NETWORK_ERROR') same('mistral-large-latest', $error->details['model'] ?? null);
    }
    $truncated = providerError(fn() => mappingProviderWith(fn(): array => chatReply('{"candidates": [', 'length'))->complete('S', 'U'));
    same(['INVALID_MODEL_RESPONSE', 'truncated'], [$truncated->errorCode, $truncated->details['reason']]);
    $list = providerError(fn() => mappingProviderWith(fn(): array => chatReply('[1,2]'))->complete('S', 'U'));
    same('invalid_json', $list->details['reason']);
});

test('reasoning replies with thinking and text chunks yield only the text answer', function (): void {
    $provider = mappingProviderWith(fn(): array => ['status' => 200, 'body' => json_encode(['model' => 'mistral-large-latest', 'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => [
        ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => '{"not": "the answer"}']]],
        ['type' => 'text', 'text' => '{"candidates": [{"graphId": "22"}]}'],
    ]]]]])]);
    same(['candidates' => [['graphId' => '22']]], $provider->complete('S', 'U')['json']);
});
