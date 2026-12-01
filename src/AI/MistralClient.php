<?php
declare(strict_types=1);

namespace Customs\AI;

use Closure;
use Customs\Config;
use Customs\Http\ApiError;

final class MistralClient
{
    public function __construct(private readonly Config $config, private readonly ?Closure $transport = null) {}

    public function ocr(string $path, string $mime, array $pages): array
    {
        $result = null; $failure = null;
        $this->ocrBatch(['single' => ['path' => $path, 'mime' => $mime, 'pages' => $pages]], dirname($path), static function ($id, $response, $error) use (&$result, &$failure): void { $result = $response; $failure = $error; });
        if ($failure !== null) throw $failure;
        return $result;
    }

    public function ocrBatch(array $requests, string $directory, callable $complete): void
    {
        $key = (string) $this->config->get('mistral_api_key');
        if ($key === '') throw new ApiError('MISTRAL_NOT_CONFIGURED', 'Ключ Mistral не настроен на backend.', 503);
        $headers = ['Authorization: Bearer ' . $key, 'Content-Type: application/json'];
        $transfers = [];
        foreach ($requests as $id => $request) $transfers[$id] = ['path' => $request['path'], 'payload' => $this->ocrPayload($request['mime'], $request['pages'])];
        $receive = function ($id, ?array $response, ?\Throwable $error) use ($complete): void {
            $decoded = null;
            if ($error === null) {
                try { $decoded = $this->decode($response); }
                catch (\Throwable $failure) { $error = $failure; }
            }
            $complete($id, $decoded, $error);
        };
        if ($this->transport === null) {
            (new ParallelOcrTransport($this->config))->send('https://api.mistral.ai/v1/ocr', $transfers, $headers, $directory, $receive);
            return;
        }
        // Injectable transport is for offline tests; production uses curl_multi above.
        foreach ($transfers as $id => $request) {
            $response = null; $error = null;
            try {
                $body = new OcrRequestBody($request['path'], $request['payload']);
                $json = '';
                while (($chunk = $body->read(65_536)) !== '') $json .= $chunk;
                $response = ($this->transport)('https://api.mistral.ai/v1/ocr', json_decode($json, true, 256, JSON_THROW_ON_ERROR), $headers);
            } catch (\Throwable $failure) { $error = $failure; }
            $receive($id, $response, $error);
        }
    }

    private function ocrPayload(string $mime, array $pages): array
    {
        $data = 'data:' . $mime . ';base64,';
        return [
            'model' => $this->config->get('ocr_model'),
            'document' => str_starts_with($mime, 'image/') ? ['type' => 'image_url','image_url' => $data] : ['type' => 'document_url','document_url' => $data],
            'pages' => $pages, 'include_blocks' => true, 'table_format' => 'html',
            'confidence_scores_granularity' => 'block', 'include_image_base64' => false,
        ];
    }

    public function structured(string $system, string $input): array
    {
        $payload = $this->structuredPayload($system, $input);
        $requestBytes = strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        try {
            return $this->request('/chat/completions', $payload);
        } catch (ApiError $error) {
            throw new ApiError($error->errorCode, $error->getMessage(), $error->status, [
                ...$error->details,
                'mappingModel' => (string) $payload['model'],
                'requestBytes' => $requestBytes,
            ]);
        }
    }

    /** Build the exact JSON body used for a structured mapping request. */
    public function structuredPayload(string $system, string $input): array
    {
        return [
            'model' => $this->config->get('mapping_model'), 'temperature' => 0, 'max_tokens' => 16000,
            'messages' => [['role' => 'system','content' => $system], ['role' => 'user','content' => $input]],
            'response_format' => ['type' => 'json_object'],
        ];
    }

    public function structuredPayloadBytes(string $system, string $input): int
    {
        return strlen(json_encode($this->structuredPayload($system, $input), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function request(string $endpoint, array $payload): array
    {
        $key = (string) $this->config->get('mistral_api_key');
        if ($key === '') throw new ApiError('MISTRAL_NOT_CONFIGURED', 'Ключ Mistral не настроен на backend.', 503);
        $headers = ['Authorization: Bearer ' . $key, 'Content-Type: application/json'];
        if ($this->transport !== null) {
            $response = ($this->transport)('https://api.mistral.ai/v1' . $endpoint, $payload, $headers);
        } else {
            $body = ''; $responseHeaders = []; $oversized = false;
            $curl = curl_init('https://api.mistral.ai/v1' . $endpoint);
            curl_setopt_array($curl, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $this->config->get('http_timeout'),
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$oversized): int {
                    if (strlen($body) + strlen($chunk) > 16_777_216) { $oversized = true; return 0; }
                    $body .= $chunk; return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    if (str_contains($line, ':')) { [$name,$value] = explode(':', $line, 2); $responseHeaders[strtolower(trim($name))] = trim($value); }
                    return strlen($line);
                },
            ]);
            $success = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlErrno = curl_errno($curl);
            $totalTimeUs = curl_getinfo($curl, CURLINFO_TOTAL_TIME_T);
            $connectTimeUs = curl_getinfo($curl, CURLINFO_CONNECT_TIME_T);
            curl_close($curl);
            if ($oversized) throw new ApiError('MISTRAL_RESPONSE_LIMIT', 'Ответ распознавания превышает безопасный объём.', 502);
            if ($success === false) throw new ApiError('NETWORK_ERROR', 'Нет ответа Mistral. Состояние этапа сохранено для ограниченного повтора.', 502, [
                'outcomeUnknown' => true,
                'transportCode' => self::safeTransportFailureCode($curlErrno),
                'transportErrno' => $curlErrno,
                'transportElapsedMs' => is_numeric($totalTimeUs) ? (int) round((float) $totalTimeUs / 1000) : null,
                'transportConnectMs' => is_numeric($connectTimeUs) ? (int) round((float) $connectTimeUs / 1000) : null,
            ]);
            $response = ['status' => $status, 'headers' => $responseHeaders, 'body' => $body];
        }
        return $this->decode($response, $payload);
    }

    private function decode(array $response, ?array $requestPayload = null): array
    {
        $status = (int) ($response['status'] ?? 0);
        $providerDetails = $this->providerErrorDetails($response, $status, $requestPayload);
        $retryAfter = $response['headers']['retry-after'] ?? null;
        if ($status === 429) throw new ApiError('MISTRAL_RATE_LIMIT', 'Достигнут лимит запросов Mistral. Обработка будет повторена.', 429, [...$providerDetails, 'retryAfter' => is_numeric($retryAfter) ? min(300, (int) $retryAfter) : 0]);
        if ($status >= 500 || $status === 0) throw new ApiError('MISTRAL_TEMPORARY', 'Mistral временно недоступен.', 502, $providerDetails);
        if ($status === 401 || $status === 403) throw new ApiError('MISTRAL_AUTH', 'Mistral не принял ключ или доступ к модели.', 503, $providerDetails);
        if ($status === 402) throw new ApiError('MISTRAL_BILLING', 'Mistral сообщает о недоступном балансе или оплате.', 503, $providerDetails);
        if ($status === 400 && (($providerDetails['providerCode'] ?? null) === '3059' || ($providerDetails['providerType'] ?? null) === 'invalid_request_prompt_too_long')) {
            throw new ApiError('MISTRAL_CONTEXT_LIMIT', 'Запрос превышает контекстное окно модели Mistral.', 502, $providerDetails);
        }
        if ($status < 200 || $status >= 300) throw new ApiError('MISTRAL_REQUEST', 'Mistral отклонил запрос.', 502, $providerDetails);
        try { $decoded = json_decode($response['body'], true, 256, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new ApiError('MISTRAL_RESPONSE', 'Mistral вернул нечитаемый структурированный ответ.', 502); }
        if (!is_array($decoded)) throw new ApiError('MISTRAL_RESPONSE', 'Неверный формат ответа Mistral.', 502);
        return $decoded;
    }

    /** Keep bounded diagnostics only; never retain the provider body or request. */
    private function providerErrorDetails(array $response, int $status, ?array $requestPayload = null): array
    {
        $details = ['providerStatus' => $status];
        try { $body = json_decode((string) ($response['body'] ?? ''), true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return $details; }
        if (!is_array($body)) return $details;
        $error = is_array($body['error'] ?? null) ? $body['error'] : $body;
        foreach (['type' => 'providerType', 'code' => 'providerCode'] as $source => $target) {
            $value = $error[$source] ?? null;
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', (string) $value)) continue;
            $details[$target] = (string) $value;
        }
        $param = $error['param'] ?? null;
        if (is_string($param) && preg_match('/^[A-Za-z0-9_.\[\]-]{1,120}$/D', $param)) {
            $details['providerParam'] = $param;
        }
        $message = $this->safeProviderMessage($error['message'] ?? null, $requestPayload);
        if ($message !== null) $details['providerMessage'] = $message;
        return $details;
    }

    private function safeProviderMessage(mixed $message, ?array $requestPayload): ?string
    {
        if (!is_string($message) || $message === '' || strlen($message) > 4096) return null;
        $message = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $message);
        if (!is_string($message)) return null;
        $message = preg_replace('/\s+/u', ' ', trim($message));
        if (!is_string($message) || $message === '') return null;

        $characters = preg_split('//u', $message, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($characters)) return null;
        if (count($characters) > 320) $message = implode('', array_slice($characters, 0, 320));

        // If the provider echoes a credential or opaque token, omit the whole message.
        if (preg_match('/\bmstrl_[A-Za-z0-9_-]{12,}\b/i', $message)
            || preg_match('/\bBearer\s+\S+/i', $message)
            || preg_match('/\b(?:api[_-]?key|access[_-]?token|authorization)\s*[:=]\s*[^\s,;]+/i', $message)
            || preg_match('/\b[A-Za-z0-9_-]{40,}\b/', $message)) {
            return null;
        }

        $userContent = $requestPayload['messages'][1]['content'] ?? null;
        if (is_string($userContent) && $this->containsSourceExcerpt($message, $userContent)) return null;
        return $message;
    }

    private function containsSourceExcerpt(string $message, string $userContent): bool
    {
        $normalise = static function (string $value): string {
            $value = preg_replace('/\s+/u', ' ', trim($value));
            if (!is_string($value)) return '';
            return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        };
        $source = $normalise($userContent);
        $message = $normalise($message);
        $characters = preg_split('//u', $message, -1, PREG_SPLIT_NO_EMPTY);
        if ($source === '' || !is_array($characters) || count($characters) < 24) return false;
        for ($offset = 0, $length = count($characters) - 24; $offset <= $length; $offset++) {
            $excerpt = implode('', array_slice($characters, $offset, 24));
            if (str_contains($source, $excerpt)) return true;
        }
        return false;
    }

    /** Map cURL's detailed error text to a bounded reason that cannot contain request data. */
    private static function safeTransportFailureCode(int $errno): string
    {
        return match ($errno) {
            CURLE_OPERATION_TIMEDOUT => 'timeout',
            CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY => 'dns',
            CURLE_COULDNT_CONNECT => 'connect',
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CACERT => 'tls',
            CURLE_SEND_ERROR => 'send',
            CURLE_RECV_ERROR, CURLE_GOT_NOTHING => 'receive',
            default => 'network',
        };
    }
}
