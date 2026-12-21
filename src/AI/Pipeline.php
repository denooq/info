<?php
declare(strict_types=1);

namespace Customs\AI;

use Customs\Config;
use Customs\Documents\Intake;
use Customs\Domain\DeclarationDate;
use Customs\Domain\TariffDefaults;
use Customs\FieldMapping\DraftFiller;
use Customs\FieldMapping\FieldMappingRun;
use Customs\FieldMapping\IntakeClassifier;
use Customs\FieldMapping\MappingProvider;
use Customs\FieldMapping\MappingRequestBuilder;
use Customs\FieldMapping\MistralMappingProvider;
use Customs\FieldMapping\OcrAssembler;
use Customs\Http\ApiError;
use Customs\Jobs\Queue;
use Customs\Storage\SessionStore;

/**
 * Upload -> parallel OCR jobs -> one mapping job: split and classify new files into document blocks (intake),
 * ocr.json by block, model, quote check, priority -> mapping.json -> draft and the documents step.
 * See docs/document-ocr.md and docs/declaration-field-mapping.md.
 */
final class Pipeline
{
    private Queue $queue;
    private Ocr $ocr;
    private MappingProvider $mappingProvider;
    private MappingProvider $intakeProvider;
    private MappingProvider $tnvedProvider;

    public function __construct(private readonly Config $config, private readonly SessionStore $store, MistralClient $client, ?OcrProvider $ocrProvider = null, ?MappingProvider $mappingProvider = null, ?MappingProvider $intakeProvider = null)
    {
        $this->queue = new Queue($config, $store);
        $this->ocr = new Ocr($config, $ocrProvider ?? $client);
        $this->mappingProvider = $mappingProvider ?? MistralMappingProvider::fromConfig($config, $client);
        $this->intakeProvider = $intakeProvider ?? $this->mappingProvider;
        // Graph 33 is picked by a fast model (`tnved_model`); an injected provider (tests) answers for it too.
        $this->tnvedProvider = $mappingProvider ?? MistralMappingProvider::forModel($config, $client, (string) $config->get('tnved_model'));
    }

    /**
     * "Далее" on the documents step. Without added or removed documents it opens the review; otherwise new files are
     * recognized and the whole set is split and mapped again, and the user stays on the documents step.
     */
    public function next(string $sessionId): array
    {
        $state = $this->store->read($sessionId);
        foreach ($state['jobs'] as $job) if (in_array($job['kind'], ['ocr', 'mapping'], true) && in_array($job['status'], ['queued', 'running'], true)) return $state;
        if (!Intake::of($state)['pending']) {
            if ($state['phase'] !== 'documents') return $state;
            return $this->store->mutate($sessionId, null, function (array $current): array { $current['phase'] = 'reviewing'; return $current; }, false);
        }
        // Every file deleted: the draft stays as filled and the review opens without another upload.
        if ($state['documents'] === []) return $this->store->mutate($sessionId, null, function (array $current): array { $current['intake']['pending'] = false; $current['phase'] = 'reviewing'; return $current; }, false);
        $this->store->mutate($sessionId, null, function (array $current): array { $current['phase'] = 'recognizing'; $current['error'] = null; return $current; }, false);
        foreach ($state['documents'] as $document) {
            if ($document['status'] !== 'pending') continue;
            $step = $document['extension'] === 'xlsx' ? $document['pages'] : Ocr::CHUNK_PAGES;
            for ($start = 0; $start < $document['pages']; $start += $step) $this->queue->enqueue($sessionId, 'ocr', $document['id'], false, $start);
        }
        $this->scheduleMapping($sessionId, true);
        return $this->store->read($sessionId);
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
        // After the first run the set is mapped again only through "Далее" on the documents step or an explicit retry.
        if (!$retry && !in_array($state['phase'], ['uploading', 'recognizing'], true)) return;
        foreach ($state['jobs'] as $job) if ($job['kind'] === 'ocr' && in_array($job['status'], ['queued', 'running'], true)) return;
        foreach ($state['documents'] as $document) if (!in_array($document['status'], ['recognized', 'error'], true)) return;
        if (!array_filter($state['documents'], static fn(array $document): bool => $document['status'] === 'recognized')) {
            if ($state['phase'] === 'recognizing') $this->store->mutate($sessionId, null, function (array $current): array {
                $current['phase'] = 'documents';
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
        $intake = $this->classify($state, $directory);
        foreach ($intake['segments'] as $fileId => $segments) $state = Intake::withClassification($state, (string) $fileId, $segments);
        $mapping = (new FieldMappingRun($this->config, $this->mappingProvider))->execute($state, $directory, $today);
        // The TNVED advisor needs the goods of the filled draft: it runs on a preview of the result (DT-TNVED «Выбор»).
        $tnved = null;
        if (($mapping['error'] ?? null) === null) {
            $advisor = new TnvedAdvisor($this->tnvedProvider);
            $tnved = $advisor->advise($advisor->requests((new DraftFiller())->fill($state, $mapping)));
        }
        return ['mapping' => $mapping, 'intake' => $intake, 'tnved' => $tnved];
    }

    /** Splits and classifies files that have no blocks yet; a failed file or an unusable answer leaves the file ignored. */
    private function classify(array $state, string $directory): array
    {
        $result = ['segments' => [], 'usage' => [], 'model' => null, 'error' => null];
        $files = [];
        $assembler = new OcrAssembler($this->config);
        foreach (Intake::unclassifiedFiles($state) as $fileId) {
            $document = $state['documents'][$fileId];
            $pages = $document['status'] === 'recognized' ? $assembler->filePages($document, $directory)['pages'] : [];
            $files[] = ['fileId' => $fileId, 'fileName' => $document['name'], 'pageCount' => max(1, (int) $document['pages'], ...array_column($pages, 'page')), 'pages' => $pages];
        }
        if ($files === []) return $result;
        try {
            return [...(new IntakeClassifier($this->intakeProvider))->classify($files), 'error' => null];
        } catch (ApiError $error) {
            if (in_array($error->errorCode, FieldMappingRun::TRANSIENT, true)) throw $error;
            return [...$result, 'segments' => array_fill_keys(array_column($files, 'fileId'), []), 'error' => FieldMappingRun::safeError($error)];
        }
    }

    private function applyMapping(array $state, array $payload, array $job): array
    {
        $mapping = $payload['mapping'];
        $unclassified = Intake::unclassifiedFiles($state);
        foreach ($payload['intake']['segments'] ?? [] as $fileId => $segments) if (in_array((string) $fileId, $unclassified, true)) $state = Intake::withClassification($state, (string) $fileId, $segments);
        $intake = Intake::of($state);
        $intake['pending'] = false;
        $intake['error'] = $payload['intake']['error'] ?? null;
        $state['intake'] = $intake;
        $state = (new DraftFiller())->fill($state, $mapping);
        $state['draft'] = DeclarationDate::defaults($state['draft'], $this->store->now());
        $state = TnvedAdvisor::apply($state, $payload['tnved'] ?? null);
        $state = (new TariffDefaults())->apply($state);
        $state['fieldMapping'] = FieldMappingRun::summary($mapping);
        $state['phase'] = 'documents';
        $error = $mapping['error'] ?? null;
        $state['error'] = $error === null ? null : ['code' => 'MAPPING_' . $error['code'], 'message' => $error['message'], 'details' => $error['details'] ?? []];
        // New blocks change the set fingerprint; the run that produced them must not be scheduled again.
        $state['fieldMappingFingerprint'] = $this->queue->fingerprint($state, 'mapping', null);
        return $state;
    }
}
