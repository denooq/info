<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Config;
use Customs\Http\ApiError;

/**
 * One mapping run on a session: snapshot ocr.json, ask the model, verify and select,
 * write mapping.json. A failed AI step yields mapping.json with status "failed" and a safe error.
 */
final class FieldMappingRun
{
    public const TRANSIENT = ['MISTRAL_RATE_LIMIT', 'MISTRAL_TEMPORARY', 'NETWORK_ERROR'];
    private const SAFE_DETAILS = ['provider', 'model', 'requestBytes', 'limitBytes', 'measuredBytes', 'providerStatus', 'providerType', 'providerCode', 'reason', 'transportCode', 'retryAfter'];

    public function __construct(private readonly Config $config, private readonly MappingProvider $provider) {}

    public function execute(array $state, string $directory, string $today): array
    {
        $ocr = (new OcrAssembler($this->config))->write($state, $directory);
        try {
            $model = (new ModelMapping($this->provider, (int) $this->config->get('field_mapping_context_bytes')))->run($ocr, (new FieldCatalog())->targets());
            $mapping = (new MappingAssembler())->assemble($ocr, $model, $today);
        } catch (ApiError $error) {
            // Transient provider failures go back to the job queue, which retries them with backoff.
            if (in_array($error->errorCode, self::TRANSIENT, true)) throw $error;
            $mapping = MappingAssembler::failed(self::safeError($error), $this->provider->name(), $this->provider->model());
        }
        OcrAssembler::writeJson($directory . '/' . MappingAssembler::FILE, $mapping);
        return $mapping;
    }

    public static function read(string $directory): ?array
    {
        $path = $directory . '/' . MappingAssembler::FILE;
        if (!is_file($path)) return null;
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Compact projection stored in the session state and returned by /api/session; no document text. */
    public static function summary(array $mapping): array
    {
        return [
            'status' => $mapping['status'],
            'summary' => $mapping['summary'] ?? [],
            'provider' => $mapping['provider'] ?? null,
            'model' => $mapping['model'] ?? null,
            'promptVersion' => $mapping['promptVersion'] ?? null,
            'usage' => $mapping['usage'] ?? [],
            'error' => $mapping['error'] ?? null,
            'targets' => self::targets($mapping),
        ];
    }

    /** Graph/entity targets in the shape GraphProjection::mappingResults used for v2; statuses only, no quotes. */
    private static function targets(array $mapping): array
    {
        $targets = [];
        foreach ($mapping['fields'] ?? [] as $field) {
            $key = $field['graphId'] . '|' . ($field['entityId'] ?? '');
            $targets[$key] ??= ['graphId' => $field['graphId'], 'entityId' => $field['entityId'], 'status' => $field['status'], 'reason' => $field['reason'], 'fields' => []];
            if ($field['field'] !== null) $targets[$key]['fields'][] = ['fieldId' => $field['field'], 'address' => $field['address'], 'status' => $field['status'], 'alternatives' => []];
            $rank = ['conflict' => 3, 'found' => 2, 'not_found' => 1];
            if (($rank[$field['status']] ?? 0) > ($rank[$targets[$key]['status']] ?? 0)) { $targets[$key]['status'] = $field['status']; $targets[$key]['reason'] = $field['reason']; }
        }
        return array_values($targets);
    }

    /** mappingResults for a session (state carries the fieldMapping summary). */
    public static function projection(array $state): array
    {
        $summary = $state['fieldMapping'] ?? [];
        $outcome = match ($summary['status'] ?? null) { 'completed' => 'completed', 'failed' => 'failed', 'running' => 'running', default => 'idle' };
        return ['version' => MappingAssembler::VERSION, 'complete' => in_array($outcome, ['completed', 'failed'], true), 'outcome' => $outcome, 'targets' => $summary['targets'] ?? [], 'dtsFacts' => []];
    }

    public static function safeError(ApiError $error): array
    {
        return ['code' => $error->errorCode, 'message' => $error->getMessage(), 'details' => array_intersect_key($error->details, array_flip(self::SAFE_DETAILS))];
    }
}
