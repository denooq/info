<?php
declare(strict_types=1);

namespace Customs\AI;

use Customs\Config;
use Customs\Domain\DeclarationDate;
use Customs\Domain\TariffDefaults;
use Customs\FieldMapping\DraftFiller;
use Customs\FieldMapping\FieldMappingRun;
use Customs\FieldMapping\MappingProvider;
use Customs\FieldMapping\MappingRequestBuilder;
use Customs\FieldMapping\MistralMappingProvider;
use Customs\Http\ApiError;
use Customs\Jobs\Queue;
use Customs\Storage\SessionStore;

/**
 * Upload -> parallel OCR jobs -> ocr.json -> one mapping job (model, quote check, priority) -> mapping.json -> draft.
 * See docs/document-ocr.md and docs/declaration-field-mapping.md.
 */
final class Pipeline
{
    private Queue $queue;
    private Ocr $ocr;
    private MappingProvider $mappingProvider;

    public function __construct(private readonly Config $config, private readonly SessionStore $store, MistralClient $client, ?OcrProvider $ocrProvider = null, ?MappingProvider $mappingProvider = null)
    {
        $this->queue = new Queue($config, $store);
        $this->ocr = new Ocr($config, $ocrProvider ?? $client);
        $this->mappingProvider = $mappingProvider ?? MistralMappingProvider::fromConfig($config, $client);
    }

    public function start(string $sessionId, bool $retry = false, bool $mappingOnly = false): array
    {
        $state = $this->store->read($sessionId);
        if ($retry && ($state['mappingNeedsExplicitRetry'] ?? false)) $state = $this->store->mutate($sessionId, null, function (array $current): array { unset($current['mappingNeedsExplicitRetry']); return $current; }, false);
        if ($state['documents'] === []) throw new ApiError('DOCUMENTS_REQUIRED', 'Сначала приложите документы.');
        foreach ($state['jobs'] as $job) if (in_array($job['kind'], ['ocr', 'mapping'], true) && in_array($job['status'], ['queued', 'running'], true)) return $state;
        if ($mappingOnly) {
            if (!$retry) throw new ApiError('MAPPING_RETRY_REQUIRED', 'Повтор сопоставления должен быть явно запрошен.', 422);
            if (!array_filter($state['documents'], static fn(array $document): bool => $document['status'] === 'recognized')) {
                throw new ApiError('MAPPING_OCR_REQUIRED', 'Нет распознанных документов для повторного сопоставления.', 409);
            }
            foreach ($state['documents'] as $document) if (!in_array($document['status'], ['recognized', 'error'], true)) {
                throw new ApiError('MAPPING_OCR_INCOMPLETE', 'Сначала завершите распознавание документов.', 409);
            }
            $this->scheduleMapping($sessionId, true);
            return $this->store->read($sessionId);
        }
        foreach ($state['documents'] as $document) {
            $step = $document['extension'] === 'xlsx' ? $document['pages'] : Ocr::CHUNK_PAGES;
            for ($start = 0; $start < $document['pages']; $start += $step) $this->queue->enqueue($sessionId, 'ocr', $document['id'], $retry, $start);
        }
        $this->scheduleMapping($sessionId, $retry);
        return $this->store->read($sessionId);
    }

    public function tick(int $maxJobs = 100, ?string $onlySessionId = null): array
    {
        $handlers = [
            'ocr' => ['run' => $this->ocr->run(...), 'runBatch' => $this->ocr->runBatch(...), 'apply' => $this->ocr->apply(...)],
            'mapping' => ['run' => $this->runMapping(...), 'apply' => $this->applyMapping(...), 'changesData' => true],
        ];
        $result = $this->queue->tick($handlers, $maxJobs, 150, $onlySessionId, fn(string $id) => $this->scheduleMapping($id, false));
        foreach (glob($this->config->get('runtime_dir') . '/sessions/*', GLOB_ONLYDIR) as $directory) {
            $id = basename($directory);
            if (!preg_match('/^[a-f0-9]{64}$/D', $id)) continue;
            if ($onlySessionId !== null && $id !== $onlySessionId) continue;
            try { $this->scheduleMapping($id, false); }
            catch (ApiError $error) { if ($error->errorCode !== 'SESSION_EXPIRED') throw $error; }
        }
        return $result;
    }

    /** One mapping job per OCR result set, once every file is recognized or failed; a retry reuses the OCR caches. */
    private function scheduleMapping(string $sessionId, bool $retry): void
    {
        $state = $this->store->read($sessionId);
        if (($state['mappingNeedsExplicitRetry'] ?? false) && !$retry) return;
        if ($state['documents'] === []) return;
        foreach ($state['jobs'] as $job) if ($job['kind'] === 'ocr' && in_array($job['status'], ['queued', 'running'], true)) return;
        foreach ($state['documents'] as $document) if (!in_array($document['status'], ['recognized', 'error'], true)) return;
        if (!array_filter($state['documents'], static fn(array $document): bool => $document['status'] === 'recognized')) {
            if ($state['phase'] === 'recognizing') $this->store->mutate($sessionId, null, function (array $current): array {
                $current['phase'] = 'reviewing';
                $current['error'] ??= ['code' => 'OCR_ALL_FAILED', 'message' => 'Документы не распознаны. Заполните графы вручную или повторите неуспешные файлы.'];
                return $current;
            }, false);
            return;
        }
        $fingerprint = $this->queue->fingerprint($state, 'mapping', null);
        if (($state['fieldMappingFingerprint'] ?? null) === $fingerprint && !$retry) return;
        $this->store->mutate($sessionId, null, function (array $current) use ($fingerprint): array {
            // A finished job with the same fingerprint would block an explicit retry in the queue.
            foreach ($current['jobs'] as $id => $job) if ($job['kind'] === 'mapping' && $job['status'] === 'done') $current['jobs'][$id]['status'] = 'cancelled';
            $current['fieldMappingFingerprint'] = $fingerprint;
            $current['fieldMapping'] = ['status' => 'running', 'summary' => [], 'provider' => $this->mappingProvider->name(), 'model' => $this->mappingProvider->model(), 'promptVersion' => MappingRequestBuilder::PROMPT_VERSION, 'usage' => [], 'error' => null, 'targets' => $current['fieldMapping']['targets'] ?? []];
            return $current;
        }, false);
        $this->queue->enqueue($sessionId, 'mapping', null, $retry);
    }

    private function runMapping(array $job, array $state, string $directory): array
    {
        $today = DeclarationDate::today($this->store->now());
        return ['mapping' => (new FieldMappingRun($this->config, $this->mappingProvider))->execute($state, $directory, $today)];
    }

    private function applyMapping(array $state, array $payload, array $job): array
    {
        $mapping = $payload['mapping'];
        $state = (new DraftFiller())->fill($state, $mapping);
        $state['draft'] = DeclarationDate::defaults($state['draft'], $this->store->now());
        $state = (new TariffDefaults())->apply($state);
        $state['fieldMapping'] = FieldMappingRun::summary($mapping);
        $state['phase'] = 'reviewing';
        $error = $mapping['error'] ?? null;
        $state['error'] = $error === null ? null : ['code' => 'MAPPING_' . $error['code'], 'message' => $error['message'], 'details' => $error['details'] ?? []];
        return $state;
    }
}
