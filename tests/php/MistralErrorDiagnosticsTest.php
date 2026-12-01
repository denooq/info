<?php
declare(strict_types=1);

use Customs\AI\MistralClient;
use Customs\Config;
use Customs\Http\ApiError;
use Customs\Jobs\Queue;
use Customs\Storage\SessionStore;

test('cURL failures map to bounded transport categories', function (): void {
    $method = new ReflectionMethod(MistralClient::class, 'safeTransportFailureCode');
    same('timeout', $method->invoke(null, CURLE_OPERATION_TIMEDOUT));
    same('dns', $method->invoke(null, CURLE_COULDNT_RESOLVE_HOST));
    same('tls', $method->invoke(null, CURLE_SSL_CONNECT_ERROR));
    same('network', $method->invoke(null, -1));
});

test('Mistral 3051 keeps a safe parameter and a bounded generic message', function (): void {
    $client = new MistralClient(new Config(['mistral_api_key' => 'test-placeholder', 'mapping_model' => 'mistral-small-2603']),
        static fn() => ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => [
            'type' => 'invalid_request_invalid_args', 'code' => '3051', 'param' => 'messages[1].content',
            'message' => "Invalid arguments\nfor messages[1].content",
        ], 'request_id' => 'must-not-be-kept'], JSON_THROW_ON_ERROR)]);

    try {
        $client->structured('system prompt', '{"graph":"2"}');
        throw new RuntimeException('Expected the provider request to fail.');
    } catch (ApiError $error) {
        same('MISTRAL_REQUEST', $error->errorCode);
        same(400, $error->details['providerStatus']);
        same('3051', $error->details['providerCode']);
        same('messages[1].content', $error->details['providerParam']);
        same('Invalid arguments for messages[1].content', $error->details['providerMessage']);
        truth(!array_key_exists('request_id', $error->details));
        truth(!array_key_exists('rawBody', $error->details));
        truth(!array_key_exists('requestPayload', $error->details));
    }
});

test('Queue exposes bounded network diagnostics after terminal mapping failure', function (): void {
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-network-diagnostic-' . bin2hex(random_bytes(6)), 'job_attempts' => 1]);
    $store = new SessionStore($config); $created = $store->create(); $id = $created['state']['id'];
    (new Queue($config, $store))->enqueue($id, 'mapping');
    $handler = ['mapping' => [
        'run' => static function (): never {
            throw new ApiError('NETWORK_ERROR', 'No response.', 502, [
                'transportCode' => 'timeout', 'transportErrno' => 28, 'transportElapsedMs' => 120001, 'transportConnectMs' => 10002,
                'rawError' => 'private source and server details', 'requestPayload' => 'private OCR content',
            ]);
        },
        'apply' => static fn(array $state): array => $state,
    ]];
    (new Queue($config, $store))->tick($handler);
    $state = $store->read($id); $public = $store->publicView($state);
    same('failed', array_values($state['jobs'])[0]['status']);
    same('timeout', $public['error']['details']['transportCode']);
    same(28, $public['error']['details']['transportErrno']);
    same('timeout', $public['graphMappingFailures'][0]['transportCode']);
    same(120001, $public['graphMappingFailures'][0]['transportElapsedMs']);
    $serialized = json_encode($public, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    truth(!str_contains($serialized, 'private source and server details'));
    truth(!str_contains($serialized, 'private OCR content'));
});

test('Mistral diagnostics omit reflected document text and secret-like values', function (): void {
    $documentText = 'The confidential invoice account reference is ZXQ-8821-ALPHA and should stay private.';
    $client = new MistralClient(new Config(['mistral_api_key' => 'test-placeholder', 'mapping_model' => 'mistral-small-2603']),
        static fn() => ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => [
            'code' => '3051', 'param' => 'messages[1].content', 'message' => 'Invalid argument near: ' . $documentText,
        ]], JSON_THROW_ON_ERROR)]);
    try {
        $client->structured('system prompt', json_encode(['ocr' => $documentText], JSON_THROW_ON_ERROR));
        throw new RuntimeException('Expected the provider request to fail.');
    } catch (ApiError $error) {
        same('messages[1].content', $error->details['providerParam']);
        truth(!array_key_exists('providerMessage', $error->details), 'A reflected document excerpt must be omitted.');
    }

    $secretClient = new MistralClient(new Config(['mistral_api_key' => 'test-placeholder', 'mapping_model' => 'mistral-small-2603']),
        static fn() => ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => [
            'code' => '3051', 'param' => 'messages[1].content', 'message' => 'Rejected Bearer abcdefghijklmnopqrstuvwxyz0123456789',
        ]], JSON_THROW_ON_ERROR)]);
    try {
        $secretClient->structured('system prompt', 'safe input');
        throw new RuntimeException('Expected the provider request to fail.');
    } catch (ApiError $error) {
        truth(!array_key_exists('providerMessage', $error->details), 'A secret-like message must be omitted.');
    }
});

test('Mistral diagnostic parameter is validated and message length is bounded', function (): void {
    $longMessage = str_repeat('Reason ', 80);
    $client = new MistralClient(new Config(['mistral_api_key' => 'test-placeholder', 'mapping_model' => 'mistral-small-2603']),
        static fn() => ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => [
            'code' => '3051', 'param' => "messages[1].content\nsecret", 'message' => $longMessage,
        ]], JSON_THROW_ON_ERROR)]);
    try {
        $client->structured('system prompt', 'safe input');
        throw new RuntimeException('Expected the provider request to fail.');
    } catch (ApiError $error) {
        truth(!array_key_exists('providerParam', $error->details), 'Invalid provider parameter must be omitted.');
        truth(strlen($error->details['providerMessage']) <= 320);
    }
});

test('Queue persists only safe 3051 diagnostics and does not retry permanent rejection', function (): void {
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-test-' . bin2hex(random_bytes(8))]);
    $store = new SessionStore($config); $created = $store->create(); $id = $created['state']['id'];
    $queue = new Queue($config, $store); $queue->enqueue($id, 'mapping');
    $calls = 0;
    $handler = ['mapping' => [
        'run' => static function () use (&$calls): never {
            $calls++;
            throw new ApiError('MISTRAL_REQUEST', 'Mistral отклонил запрос.', 502, [
                'providerStatus' => 400, 'providerType' => 'invalid_request_invalid_args', 'providerCode' => '3051',
                'providerParam' => 'messages[1].content', 'providerMessage' => 'Invalid arguments for messages[1].content',
                'requestBytes' => 179899, 'mappingModel' => 'mistral-small-2603',
                'rawBody' => 'private raw response', 'requestPayload' => 'private document content', 'ocrText' => 'private OCR',
            ]);
        },
        'apply' => static fn(array $state): array => $state,
    ]];

    $queue->tick($handler);
    $state = $store->read($id);
    $job = array_values($state['jobs'])[0];
    same(1, $calls);
    same('failed', $job['status']);
    same('MISTRAL_REQUEST', $state['error']['code']);
    foreach ([$state['error']['details'], $job['error']['details']] as $details) {
        same('messages[1].content', $details['providerParam']);
        same('Invalid arguments for messages[1].content', $details['providerMessage']);
        truth(!array_key_exists('rawBody', $details));
        truth(!array_key_exists('requestPayload', $details));
        truth(!array_key_exists('ocrText', $details));
    }
    $public = $store->publicView($state);
    truth(!str_contains(json_encode($public, JSON_THROW_ON_ERROR), 'private document content'));
    truth(!str_contains(json_encode($public, JSON_THROW_ON_ERROR), 'private raw response'));
});
