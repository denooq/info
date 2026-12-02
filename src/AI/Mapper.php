<?php
declare(strict_types=1);

namespace Customs\AI;

use Customs\Domain\GraphMappingContract;
use Customs\Http\ApiError;

/** Whole-bundle semantic mapper with bounded source windows and repairs. */
final class Mapper
{
    public const PROMPT_VERSION = 'customs-graph-mapping-v2.10.0';
    private const REPAIR_CONTEXT_RESERVE_BYTES = 24_000;
    private GraphMappingContract $contract;

    public function __construct(private readonly MistralClient $client)
    {
        $this->contract = new GraphMappingContract();
    }

    /** Build source windows against the exact serialized Mistral request body. */
    public function plan(array $manifest, int $maxContextBytes, int $maxWindows, array $knownGoods = [], array $options = []): array
    {
        $this->assertManifest($manifest);
        [$allUnits, $idMap] = $this->sourceUnits($manifest['sources']);
        if ($allUnits === []) return [];
        if ($maxContextBytes < 1 || $maxWindows < 1) throw new \InvalidArgumentException('Mapping limits must be positive.');

        $allIds = array_values(array_keys($idMap));
        $requestedIds = isset($options['sourceIds']) && is_array($options['sourceIds'])
            ? array_values(array_unique(array_filter($options['sourceIds'], 'is_string')))
            : null;
        $wanted = $requestedIds === null ? null : array_fill_keys($requestedIds, true);
        $units = $wanted === null ? $allUnits : array_values(array_filter($allUnits, static function (array $unit) use ($wanted): bool {
            if (isset($wanted[$unit['sourceId']])) return true;
            foreach ($unit['cells'] ?? [] as $cell) if (isset($wanted[$cell['sourceId']])) return true;
            return false;
        }));
        if ($units === []) return [];

        $system = $this->prompt();
        $repairReserve = min(self::REPAIR_CONTEXT_RESERVE_BYTES, max(1, intdiv($maxContextBytes, 4)));
        $planningLimit = $maxContextBytes - $repairReserve;
        $measure = function (array $candidateUnits, array $window) use ($knownGoods, $options, $system): int {
            $context = $this->context($candidateUnits, $knownGoods, $options, $window);
            $input = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            return $this->client->structuredPayloadBytes($system, $input);
        };

        $sourceIds = static function (array $candidateUnits): array {
            $ids = [];
            foreach ($candidateUnits as $unit) {
                $ids[] = $unit['sourceId'];
                foreach ($unit['cells'] ?? [] as $cell) $ids[] = $cell['sourceId'];
            }
            return array_values(array_unique($ids));
        };
        $windowFor = static function (array $candidateUnits, int $index, int $count, array $allIds, bool $wholeRun) use ($sourceIds): array {
            $ids = $sourceIds($candidateUnits);
            return [
                'index' => $index, 'count' => $count, 'sourceIds' => $ids, 'allSourceIds' => $allIds,
                'completeBundle' => $wholeRun, 'wholeBundleInWindow' => $wholeRun && count(array_diff($allIds, $ids)) === 0,
                'omittedSourceCount' => count(array_diff($allIds, $ids)),
            ];
        };

        // Use the configured maximum index/count while packing. Their serialized widths
        // are at least as large as the final values, so final-window verification is safe.
        $wholeRun = $wanted === null || count(array_intersect($allIds, $requestedIds ?? [])) === count($allIds);
        $current = []; $groups = []; $groupsWithoutRepairReserve = [];
        foreach ($units as $unit) {
            $candidate = [...$current, $unit];
            $window = $windowFor($candidate, $maxWindows - 1, $maxWindows, $allIds, $wholeRun);
            $bytes = $measure($candidate, $window);
            if ($bytes <= $planningLimit) { $current = $candidate; continue; }

            if ($current !== []) {
                $groups[] = $current;
                $current = [];
            }
            $single = [$unit];
            $singleWindow = $windowFor($single, $maxWindows - 1, $maxWindows, $allIds, $wholeRun);
            $singleBytes = $measure($single, $singleWindow);
            if ($singleBytes > $maxContextBytes) {
                throw new ApiError('MAPPING_CONTEXT_LIMIT', 'Один неделимый блок источника превышает безопасный лимит контекста.', 413, [
                    'measuredBytes' => $singleBytes, 'limitBytes' => $maxContextBytes,
                ]);
            }
            if ($singleBytes > $planningLimit) {
                $groupsWithoutRepairReserve[] = count($groups);
                $groups[] = $single;
                $current = [];
                continue;
            }
            $current = $single;
        }
        if ($current !== []) $groups[] = $current;

        if (count($groups) > $maxWindows) {
            throw new ApiError('MAPPING_WINDOW_LIMIT', 'Для полного комплекта требуется больше окон сопоставления, чем разрешено настройками.', 413, [
                'requiredWindows' => count($groups), 'limitWindows' => $maxWindows,
            ]);
        }

        $count = count($groups); $plan = [];
        foreach ($groups as $index => $group) {
            $window = $windowFor($group, $index, $count, $allIds, $wholeRun);
            $bytes = $measure($group, $window);
            $groupLimit = in_array($index, $groupsWithoutRepairReserve, true) ? $maxContextBytes : $planningLimit;
            if ($bytes > $groupLimit) {
                throw new ApiError('MAPPING_CONTEXT_LIMIT', 'Полный запрос сопоставления превышает безопасный лимит контекста.', 413, [
                    'measuredBytes' => $bytes, 'limitBytes' => $groupLimit, 'requestLimitBytes' => $maxContextBytes,
                ]);
            }
            $plan[] = [...$window, 'requestBytes' => $bytes, 'maxContextBytes' => $maxContextBytes, 'repairReserveBytes' => $maxContextBytes - $bytes];
        }
        return $plan;
    }

    /** Execute one bounded source window and repair omissions/citations at most twice. */
    public function request(array $manifest, array $knownGoods = [], array $options = []): array
    {
        $this->assertManifest($manifest);
        [$allUnits, $allIds] = $this->sourceUnits($manifest['sources']);
        if ($allUnits === []) throw new ApiError('OCR_REQUIRED', 'Нет распознанного текста для сопоставления.', 409);
        $window = $options['window'] ?? ['index' => 0, 'count' => 1, 'sourceIds' => array_keys($allIds), 'allSourceIds' => array_keys($allIds), 'completeBundle' => true, 'wholeBundleInWindow' => true, 'omittedSourceCount' => 0];
        $wanted = array_fill_keys($window['sourceIds'] ?? array_keys($allIds), true);
        $units = array_values(array_filter($allUnits, static function (array $unit) use ($wanted): bool {
            if (isset($wanted[$unit['sourceId']])) return true;
            foreach ($unit['cells'] ?? [] as $cell) if (isset($wanted[$cell['sourceId']])) return true;
            return false;
        }));
        if ($units === []) throw new ApiError('MAPPING_WINDOW_EMPTY', 'Окно сопоставления не содержит доступных источников.', 422);

        $context = $this->context($units, $knownGoods, $options, $window);
        $maxContextBytes = (int)($options['maxContextBytes'] ?? 180000);
        $prompt = $this->prompt();
        $maxRepairs = max(0, min(2, (int)($options['maxRepairs'] ?? 2)));
        $repairRequest = null; $usage = []; $calls = 0; $totalInputBytes = 0; $mapping = null; $lastCandidate = null; $failure = null; $failureDetails = [];

        for ($attempt = 0; $attempt <= $maxRepairs; $attempt++) {
            $requestContext = $context;
            if ($repairRequest !== null) $requestContext['repairRequest'] = $repairRequest;
            $input = json_encode($requestContext, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $requestBytes = $this->client->structuredPayloadBytes($prompt, $input);
            if ($requestBytes > $maxContextBytes) {
                if ($repairRequest === null) throw new ApiError('MAPPING_CONTEXT_LIMIT', 'Полный запрос сопоставления превышает безопасный лимит контекста.', 413, [
                    'measuredBytes' => $requestBytes, 'limitBytes' => $maxContextBytes,
                ]);
                $failure = 'MAPPING_REPAIR_CONTEXT_LIMIT';
                $reason = 'Исправление не поместилось в лимит контекста; предыдущие предложения сохранены как неполные.';
                $mapping = is_array($lastCandidate) ? $lastCandidate : $this->incompleteMapping([], $reason);
                if (is_array($lastCandidate)) {
                    foreach ($this->missingTargets($lastCandidate, $window) as $target) $this->upsertIncompleteResult($mapping, $target, $reason);
                    $mapping['warnings'][] = $reason;
                }
                break;
            }
            $totalInputBytes += $requestBytes;
            $candidate = null;
            try {
                $response = $this->client->structured($prompt, $input);
            } catch (ApiError $error) {
                $details = [
                    ...$error->details,
                    'requestBytes' => $requestBytes,
                    'windowIndex' => (int) ($window['index'] ?? 0),
                ];
                if ($error->errorCode === 'MISTRAL_CONTEXT_LIMIT') {
                    throw new ApiError('MAPPING_PROVIDER_CONTEXT_LIMIT', 'Mistral отклонил окно сопоставления из-за размера контекста.', 413, $details);
                }
                throw new ApiError($error->errorCode, $error->getMessage(), $error->status, $details);
            }
            $calls++;
            foreach ($response['usage'] ?? [] as $key => $value) if (is_numeric($value)) $usage[$key] = ($usage[$key] ?? 0) + $value;
            $choice = $response['choices'][0] ?? null;
            if (($choice['finish_reason'] ?? null) !== 'stop') {
                if (($choice['finish_reason'] ?? null) === 'length') {
                    $mapping = $this->incompleteMapping([], 'Ответ AI ограничен размером окна вывода.');
                    $failure = 'MAPPING_OUTPUT_LIMIT';
                    break;
                }
                throw new ApiError('MAPPING_INCOMPLETE', 'Ответ сопоставления граф не завершён.', 502);
            }

            try {
                $content = $choice['message']['content'] ?? null;
                if (!is_string($content)) throw new ApiError('GRAPH_MAPPING_SCHEMA', 'В ответе сопоставления отсутствует JSON.', 502);
                $wireResponse = json_decode($content, true, 256, JSON_THROW_ON_ERROR);
                if (!is_array($wireResponse) || array_is_list($wireResponse)) throw new ApiError('GRAPH_MAPPING_SCHEMA', 'Ответ Mistral должен быть JSON-объектом.', 502, ['schemaStage' => 'provider_json_shape']);
                $wireResponse = $this->normalizeWireResponse($wireResponse, $window);
                $candidate = $this->bindWindowCoverage($wireResponse, $window);
                $this->contract->validateResponse($candidate);
                $this->verifyEvidence($candidate, $manifest['sources'], $allIds);
                (new GraphMappingVerifier($this->contract))->verify($candidate, $manifest['sources']);
                $lastCandidate = $candidate;
                $missing = $this->missingTargets($candidate, $window);
                if ($missing !== [] && $attempt < $maxRepairs) {
                    $repairRequest = ['reason' => 'missing_graph_results', 'targets' => $missing, 'attempt' => $attempt + 1];
                    continue;
                }
                foreach ($missing as $target) $this->upsertIncompleteResult($candidate, $target, 'AI не вернул результат после ограниченных попыток исправления.');
                $mapping = $this->normalizeWindowAbsence($candidate, $window);
                break;
            } catch (ApiError $error) {
                if (!in_array($error->errorCode, ['GRAPH_MAPPING_SCHEMA', 'GRAPH_MAPPING_VALUE', 'EVIDENCE_INVALID', 'GRAPH_VALUE_CANONICAL', 'GRAPH_VALUE_CURRENCY', 'GRAPH_VALUE_SEMANTIC', 'UNIT_UNCONFIRMED'], true)) throw $error;
                $failure = $error->errorCode;
                $failureDetails = array_intersect_key($error->details, array_flip(['schemaStage','schemaKeyword','schemaMissingProperties','schemaAdditionalProperties','schemaExpectedType','schemaActualType','schemaAllowedValues','dataPath','jsonErrorCode']));
                if ($attempt < $maxRepairs) {
                    $repairRequest = ['reason' => $error->errorCode, 'diagnostic' => $failureDetails, 'instruction' => 'Верни корректный JSON-объект graph-mapping-v2 напрямую. Исправь только указанную структурную проблему. Перепроверь значения и цитаты по sourceId; не повторяй непроверенное предложение.', 'attempt' => $attempt + 1];
                    continue;
                }
                $mapping = is_array($candidate)
                    ? $this->retainVerifiedCandidates($candidate, $manifest['sources'], $allIds, $window)
                    : null;
                $mapping = $mapping
                    ?? $this->incompleteMapping([], $error->getMessage());
            } catch (\JsonException $error) {
                $failure = 'GRAPH_MAPPING_SCHEMA';
                $failureDetails = ['schemaStage' => 'provider_json_decode', 'jsonErrorCode' => $error->getCode()];
                if ($attempt < $maxRepairs) { $repairRequest = ['reason' => $failure, 'diagnostic' => $failureDetails, 'instruction' => 'Верни корректный JSON-объект graph-mapping-v2 напрямую.', 'attempt' => $attempt + 1]; continue; }
                $mapping = $this->incompleteMapping([], 'Ответ не соответствует контракту после ограниченных попыток исправления.');
            }
            break;
        }
        if (!is_array($mapping)) $mapping = $this->incompleteMapping([], 'Сопоставление не завершено.');
        $this->contract->validateResponse($mapping);
        return [
            'mapping' => $mapping, 'usage' => $usage, 'calls' => $calls, 'repairs' => max(0, $calls - 1),
            'failureCode' => $failure, 'failureDetails' => $failureDetails, 'promptVersion' => self::PROMPT_VERSION,
            'inputBytes' => $totalInputBytes, 'window' => $window,
        ];
    }

    private function context(array $units, array $knownGoods, array $options, array $window, ?array $repairRequest = null): array
    {
        $context = [
            'mappingVersion' => $this->contract->data()['schemaVersion'],
            'sourceManifestVersion' => SourceManifest::VERSION,
            'registry' => $this->contract->data(),
            'sources' => $units,
            'knownGoods' => array_values($knownGoods),
            'knownDocumentRecords' => array_values($options['knownDocumentRecords'] ?? []),
            'searchWindow' => array_intersect_key($window, array_flip(['index','count','sourceIds','completeBundle','wholeBundleInWindow','omittedSourceCount'])),
            'contextRequests' => array_values($options['contextRequests'] ?? []),
        ];
        if ($repairRequest !== null) $context['repairRequest'] = $repairRequest;
        return $context;
    }

    private function prompt(): string
    {
        $prompt = file_get_contents(dirname(__DIR__, 2) . '/resources/prompts/graph-mapping.v2.txt');
        if (!is_string($prompt) || $prompt === '') throw new \LogicException('Graph mapping prompt is missing.');
        return $prompt;
    }

    private function assertManifest(array $manifest): void
    {
        if (($manifest['version'] ?? null) !== SourceManifest::VERSION || !is_array($manifest['sources'] ?? null)) {
            throw new ApiError('SOURCE_MANIFEST_INVALID', 'Для сопоставления нужен полный манифест распознанных документов.', 422);
        }
    }

    private function missingTargets(array $mapping, array $window = []): array
    {
        $present = [];
        foreach ($mapping['results'] ?? [] as $result) {
            $key = $result['graphId'] . '/' . ($result['itemKey'] ?? '_');
            $needsRepair = ($window['wholeBundleInWindow'] ?? false) && $result['status'] === 'incomplete';
            if (($window['wholeBundleInWindow'] ?? false) && $result['status'] === 'not_found') {
                $needsRepair = array_diff($window['sourceIds'] ?? [], $result['searchedSourceIds'] ?? []) !== [];
            }
            if (!$needsRepair) $present[$key] = true;
        }
        $items = array_column($mapping['items'] ?? [], 'itemKey');
        $missing = [];
        foreach ($this->contract->positions() as $id => $position) {
            if ($position['scope'] === 'document') continue;
            $eligible = array_filter($position['bindings'], static fn(array $binding): bool => $binding['aiProposalAllowed']) !== []
                || (isset($position['positionValue']) && in_array($position['positionValue']['owner'], ['document', 'manual'], true));
            if (!$eligible) continue;
            $targets = $position['scope'] === 'goods' ? $items : [null];
            foreach ($targets as $itemKey) {
                $key = $id . '/' . ($itemKey ?? '_');
                if (!isset($present[$key])) $missing[] = ['graphId' => (string)$id, 'itemKey' => $itemKey];
            }
        }
        return $missing;
    }

    /** Normalize only bounded protocol metadata; evidence and declaration facts remain strict. */
    private function normalizeWireResponse(array $mapping, array $window): array
    {
        // These fields are protocol metadata or optional collections owned by the backend.
        // Normalize their shape before validating document facts against the strict contract.
        $mapping['schemaVersion'] = GraphMappingContract::SCHEMA_VERSION;
        foreach (['items','results','documentRecords','dtsFacts','referenceSelections','catalogRequests','contextRequests'] as $key) {
            if (!array_key_exists($key, $mapping)) { $mapping[$key] = []; continue; }
            if (!is_array($mapping[$key]) || !array_is_list($mapping[$key])) {
                throw new ApiError('GRAPH_MAPPING_SCHEMA', 'Ответ Mistral содержит некорректную структуру сопоставления.', 502, [
                    'schemaStage' => 'provider_shape', 'dataPath' => [$key],
                ]);
            }
        }
        if (!is_array($mapping['warnings'] ?? null) || !array_is_list($mapping['warnings'])) $mapping['warnings'] = [];
        else $mapping['warnings'] = array_values(array_filter($mapping['warnings'], static fn($warning): bool => is_string($warning) && trim($warning) !== ''));

        $mapping = $this->normalizeSingletonEvidence($mapping);
        $this->promoteNestedGoods($mapping);
        $graphIds = array_fill_keys(array_map('strval', array_keys($this->contract->positions())), true);
        foreach ($mapping['results'] ?? [] as $index => $result) {
            if (!is_array($result)) continue;
            // This is model-added explanatory metadata, not a declaration fact. The backend
            // owns the binding-priority rule, so discard this exact known extra property.
            unset($mapping['results'][$index]['ruleSource']);
            $graphId = $result['graphId'] ?? null;
            if (is_int($graphId) && isset($graphIds[(string)$graphId])) $mapping['results'][$index]['graphId'] = (string)$graphId;

            $position = is_string($mapping['results'][$index]['graphId'] ?? null)
                ? ($this->contract->positions()[$mapping['results'][$index]['graphId']] ?? null)
                : null;
            if (is_array($position)) {
                $mapping['results'][$index]['values'] = $this->normalizeBindingValues($mapping['results'][$index]['values'] ?? [], $position['bindings']);
                $positionValue = $mapping['results'][$index]['positionValue'] ?? null;
                if (is_array($positionValue) && isset($position['positionValue']['type'])) $mapping['results'][$index]['positionValue']['valueType'] = $position['positionValue']['type'];
            }

            // Window coverage is backend-owned. This redundant model field is discarded;
            // actual cited sourceIds in evidence are validated separately and remain strict.
            unset($mapping['results'][$index]['sourceIds']);
            if (!is_string($mapping['results'][$index]['reason'] ?? null)) $mapping['results'][$index]['reason'] = null;
        }

        $documentPosition = $this->contract->positions()['44'] ?? null;
        if (is_array($documentPosition)) foreach ($mapping['documentRecords'] as $index => $record) {
            if (is_array($record)) $mapping['documentRecords'][$index]['values'] = $this->normalizeBindingValues($record['values'] ?? [], $documentPosition['bindings']);
        }
        foreach ($mapping['dtsFacts'] as $index => $fact) {
            if (!is_array($fact) || !is_array($fact['value'] ?? null) || !is_string($fact['matrixId'] ?? null)) continue;
            $bindings = array_values(array_filter($this->contract->auxiliaryDtsFields(), static fn(array $field): bool => $field['matrixId'] === $fact['matrixId'] && $field['aiProposalAllowed']));
            $normalized = $this->normalizeBindingValues([$fact['value']], $bindings);
            if (isset($normalized[0])) $mapping['dtsFacts'][$index]['value'] = $normalized[0];
        }
        return $this->normalizeSingletonEvidence($mapping);
    }

    /** Keep only independently valid candidates after a bounded repair sequence fails. */
    private function retainVerifiedCandidates(array $candidate, array $sources, array $knownIds, array $window): ?array
    {
        $mapping = $candidate;
        for ($attempt = 0; $attempt < 32; $attempt++) {
            try {
                $this->contract->validateResponse($mapping);
                $this->verifyEvidence($mapping, $sources, $knownIds);
                (new GraphMappingVerifier($this->contract))->verify($mapping, $sources);
                $existingTargets = [];
                foreach ($mapping['results'] as $result) $existingTargets[$result['graphId'] . '/' . ($result['itemKey'] ?? '_')] = true;
                foreach ($this->missingTargets($mapping, $window) as $target) {
                    $key = $target['graphId'] . '/' . ($target['itemKey'] ?? '_');
                    if (isset($existingTargets[$key])) continue;
                    $this->upsertIncompleteResult($mapping, $target, 'AI не вернул проверенное значение для этой графы.', array_values($window['sourceIds'] ?? []));
                }
                return $this->normalizeWindowAbsence($mapping, $window);
            } catch (ApiError $validationError) {
                if (!$this->discardRejectedCandidate($mapping, $validationError)) return null;
            }
        }
        return null;
    }

    /** Drop one unsafe model proposal using its safe contract path; never rewrite its facts. */
    private function discardRejectedCandidate(array &$mapping, ApiError $error): bool
    {
        $path = $error->details['dataPath'] ?? [];
        if (!is_array($path) || $path === []) return false;

        $index = $this->pathIndex($path[1] ?? null);
        if (($error->errorCode === 'GRAPH_MAPPING_SCHEMA') && ($path[0] ?? null) === 'results'
            && $index !== null && isset($mapping['results'][$index])
            && ($error->details['schemaAdditionalProperties'] ?? []) === ['ruleSource']) {
            unset($mapping['results'][$index]['ruleSource']);
            return true;
        }

        $collection = $path[0] ?? null;
        if (!is_string($collection) || $index === null || !isset($mapping[$collection][$index])) return false;

        $valueIndex = $this->pathIndex($path[3] ?? null);
        if ($collection === 'results' && count($path) >= 4 && ($path[2] ?? null) === 'values' && $valueIndex !== null
            && array_key_exists($valueIndex, $mapping['results'][$index]['values'] ?? [])) {
            unset($mapping['results'][$index]['values'][$valueIndex]);
            $mapping['results'][$index]['values'] = array_values($mapping['results'][$index]['values']);
            $this->refreshResultStatus($mapping['results'][$index]);
            return true;
        }
        if ($collection === 'results' && ($path[2] ?? null) === 'positionValue') {
            $mapping['results'][$index]['positionValue'] = null;
            $this->refreshResultStatus($mapping['results'][$index]);
            return true;
        }
        if ($collection === 'documentRecords' && count($path) >= 4 && ($path[2] ?? null) === 'values' && $valueIndex !== null) {
            unset($mapping['documentRecords'][$index]['values'][$valueIndex]);
            $mapping['documentRecords'][$index]['values'] = array_values($mapping['documentRecords'][$index]['values']);
            if ($mapping['documentRecords'][$index]['values'] === []) unset($mapping['documentRecords'][$index]);
            return true;
        }
        if ($collection === 'dtsFacts' || $collection === 'referenceSelections' || $collection === 'catalogRequests' || $collection === 'contextRequests') {
            unset($mapping[$collection][$index]);
            $mapping[$collection] = array_values($mapping[$collection]);
            return true;
        }
        if ($collection === 'items') {
            $itemKey = $mapping['items'][$index]['itemKey'] ?? null;
            unset($mapping['items'][$index]);
            $mapping['items'] = array_values($mapping['items']);
            if (is_string($itemKey)) {
                foreach ($mapping['results'] as $resultIndex => $result) if (($result['itemKey'] ?? null) === $itemKey) unset($mapping['results'][$resultIndex]);
                foreach ($mapping['documentRecords'] as $recordIndex => $record) if (in_array($itemKey, $record['itemKeys'] ?? [], true)) unset($mapping['documentRecords'][$recordIndex]);
                foreach ($mapping['dtsFacts'] as $factIndex => $fact) if (($fact['itemKey'] ?? null) === $itemKey) unset($mapping['dtsFacts'][$factIndex]);
                foreach ($mapping['catalogRequests'] as $requestIndex => $request) if (($request['itemKey'] ?? null) === $itemKey) unset($mapping['catalogRequests'][$requestIndex]);
                $mapping['results'] = array_values($mapping['results']);
                $mapping['documentRecords'] = array_values($mapping['documentRecords']);
                $mapping['dtsFacts'] = array_values($mapping['dtsFacts']);
                $mapping['catalogRequests'] = array_values($mapping['catalogRequests']);
            }
            return true;
        }
        if ($collection === 'results' || $collection === 'documentRecords') {
            unset($mapping[$collection][$index]);
            $mapping[$collection] = array_values($mapping[$collection]);
            return true;
        }
        return false;
    }

    private function pathIndex(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) return $value;
        if (is_string($value) && preg_match('/^(?:0|[1-9]\d{0,8})$/D', $value)) return (int)$value;
        return null;
    }

    private function refreshResultStatus(array &$result): void
    {
        $values = $result['values'] ?? [];
        $hasPosition = is_array($result['positionValue'] ?? null);
        if ($values === [] && !$hasPosition) {
            $result['status'] = 'incomplete';
            $result['reason'] = 'Предложение не прошло локальную проверку источника или типа поля.';
            return;
        }
        $seen = [];
        foreach ($values as $value) {
            $fieldId = $value['fieldId'] ?? '';
            $canonical = json_encode($value['normalizedValue'] ?? null, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $seen[$fieldId][$canonical] = true;
        }
        $result['status'] = count(array_filter($seen, static fn(array $options): bool => count($options) > 1)) > 0 ? 'conflict' : 'found';
    }

    /** Move only canonical, evidence-bearing goods rows out of a commonly nested model shape. */
    private function promoteNestedGoods(array &$mapping): void
    {
        foreach ($mapping['results'] as $index => $result) {
            if (!is_array($result) || !array_key_exists('items', $result)) continue;
            $nested = $result['items'];
            if (is_array($nested) && !array_is_list($nested) && isset($nested['itemKey'])) $nested = [$nested];
            if (is_array($nested) && array_is_list($nested)) foreach ($nested as $item) {
                if (!is_array($item) || !is_string($item['itemKey'] ?? null) || trim($item['itemKey']) === ''
                    || !is_string($item['description'] ?? null) || !is_array($item['evidence'] ?? null) || $item['evidence'] === []) continue;
                $existing = null;
                foreach ($mapping['items'] as $itemIndex => $known) if (is_array($known) && ($known['itemKey'] ?? null) === $item['itemKey']) { $existing = $itemIndex; break; }
                if ($existing === null) $mapping['items'][] = array_intersect_key($item, array_flip(['itemKey','description','evidence']));
                elseif (($mapping['items'][$existing]['description'] ?? null) === $item['description']) {
                    $evidence = [...(array)($mapping['items'][$existing]['evidence'] ?? []), ...$item['evidence']];
                    $unique = [];
                    foreach ($evidence as $citation) if (is_array($citation) && is_string($citation['sourceId'] ?? null) && is_string($citation['quote'] ?? null)) {
                        $unique[$citation['sourceId'] . "\0" . $citation['quote']] = $citation;
                    }
                    $mapping['items'][$existing]['evidence'] = array_values($unique);
                }
            }
            unset($mapping['results'][$index]['items']);
        }
    }

    /** Canonicalize field identifiers from the graph binding registry; never alter cited facts. */
    private function normalizeBindingValues(mixed $values, array $bindings): array
    {
        if (is_array($values) && !array_is_list($values) && isset($values['fieldId'])) $values = [$values];
        if (!is_array($values) || !array_is_list($values)) return [];
        $eligible = array_values(array_filter($bindings, static fn(array $binding): bool => $binding['aiProposalAllowed'] ?? false));
        foreach ($values as $index => $value) {
            if (!is_array($value)) continue;
            $fieldId = $value['fieldId'] ?? null;
            $matches = array_values(array_filter($eligible, static fn(array $candidate): bool => $fieldId === $candidate['fieldId'] || $fieldId === $candidate['key'] || $fieldId === $candidate['label']));
            $binding = count($matches) === 1 ? $matches[0] : null;
            if ($binding === null && count($eligible) === 1) $binding = $eligible[0];
            if ($binding !== null) {
                $values[$index]['fieldId'] = $binding['fieldId'];
                $values[$index]['valueType'] = $binding['type'];
            }
        }
        return $values;
    }

    /** Convert a single, exact citation object to its canonical one-element list. */
    private function normalizeSingletonEvidence(array $value): array
    {
        foreach ($value as $key => $child) {
            if ($key === 'evidence' && is_array($child) && !array_is_list($child)
                && count($child) === 2 && isset($child['sourceId'], $child['quote'])
                && is_string($child['sourceId']) && is_string($child['quote'])) {
                $value[$key] = [$child];
            } elseif (is_array($child)) {
                $value[$key] = $this->normalizeSingletonEvidence($child);
            }
        }
        return $value;
    }

    /** Bind source coverage once per result on the backend instead of asking the model to repeat long ID lists. */
    private function bindWindowCoverage(array $mapping, array $window): array
    {
        $sourceIds = array_values(array_unique(array_filter($window['sourceIds'] ?? [], 'is_string')));
        foreach ($mapping['results'] ?? [] as $index => $result) {
            if (!is_array($result)) continue;
            $mapping['results'][$index]['itemKey'] ??= null;
            $mapping['results'][$index]['values'] ??= [];
            $mapping['results'][$index]['positionValue'] ??= null;
            $mapping['results'][$index]['reason'] ??= null;
            $mapping['results'][$index]['values'] = $this->bindValueDefaults($mapping['results'][$index]['values']);
            $mapping['results'][$index]['searchedSourceIds'] = $sourceIds;
            if (!in_array($mapping['results'][$index]['status'] ?? null, ['found', 'conflict', 'not_found', 'incomplete'], true)) {
                $mapping['results'][$index]['status'] = $this->inferResultStatus($mapping['results'][$index], $window);
            }
        }
        foreach ($mapping['documentRecords'] ?? [] as $index => $record) {
            if (is_array($record) && is_array($record['values'] ?? null)) $mapping['documentRecords'][$index]['values'] = $this->bindValueDefaults($record['values']);
        }
        foreach ($mapping['dtsFacts'] ?? [] as $index => $fact) {
            if (is_array($fact) && is_array($fact['value'] ?? null)) $mapping['dtsFacts'][$index]['value'] = $this->bindValueDefaults([$fact['value']])[0];
        }
        return $mapping;
    }

    /** Derive only the protocol status from cited candidates and the backend-known window completeness. */
    private function inferResultStatus(array $result, array $window): string
    {
        $valuesByField = [];
        foreach ($result['values'] ?? [] as $value) {
            if (!is_array($value) || !isset($value['fieldId'], $value['normalizedValue'])) continue;
            $valuesByField[(string)$value['fieldId']][json_encode($value['normalizedValue'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)] = true;
        }
        foreach ($valuesByField as $values) if (count($values) > 1) return 'conflict';
        if ($valuesByField !== [] || is_array($result['positionValue'] ?? null)) return 'found';
        $searchedAll = array_diff($window['sourceIds'] ?? [], $result['searchedSourceIds'] ?? []) === [];
        if (($window['wholeBundleInWindow'] ?? false) && ($window['completeBundle'] ?? false) && $searchedAll) return 'not_found';
        return 'incomplete';
    }

    /** Omitted unit/currency metadata means unknown, never a guessed quantity or currency. */
    private function bindValueDefaults(array $values): array
    {
        foreach ($values as $index => $value) {
            if (!is_array($value)) continue;
            $values[$index]['unit'] ??= null;
            $values[$index]['currency'] ??= null;
        }
        return $values;
    }

    private function incompleteResult(array $target, string $reason, array $searchedSourceIds = []): array
    {
        return ['graphId' => $target['graphId'], 'itemKey' => $target['itemKey'], 'status' => 'incomplete', 'values' => [], 'positionValue' => null, 'searchedSourceIds' => $searchedSourceIds, 'reason' => $reason];
    }

    private function upsertIncompleteResult(array &$mapping, array $target, string $reason, array $searchedSourceIds = []): void
    {
        foreach ($mapping['results'] as $index => $result) {
            if ($result['graphId'] === $target['graphId'] && ($result['itemKey'] ?? null) === ($target['itemKey'] ?? null)) {
                $mapping['results'][$index] = $this->incompleteResult($target, $reason, $searchedSourceIds);
                return;
            }
        }
        $mapping['results'][] = $this->incompleteResult($target, $reason, $searchedSourceIds);
    }

    private function incompleteMapping(array $mapping, string $reason): array
    {
        $base = ['schemaVersion' => GraphMappingContract::SCHEMA_VERSION, 'items' => [], 'results' => [], 'documentRecords' => [], 'dtsFacts' => [], 'referenceSelections' => [], 'catalogRequests' => [], 'contextRequests' => [], 'warnings' => [$reason]];
        foreach ($this->missingTargets($base) as $target) $base['results'][] = $this->incompleteResult($target, $reason);
        return $base;
    }

    private function normalizeWindowAbsence(array $mapping, array $window): array
    {
        foreach ($mapping['results'] as &$result) if ($result['status'] === 'not_found') {
            $searchedAllWindow = array_diff($window['sourceIds'] ?? [], $result['searchedSourceIds'] ?? []) === [];
            if (($window['wholeBundleInWindow'] ?? false) && ($window['completeBundle'] ?? false) && $searchedAllWindow) continue;
            $result['status'] = 'incomplete';
            $result['reason'] = 'Значение не найдено во всех источниках этого ответа; полный комплект ещё не проверен.';
        }
        unset($result);
        if (!($window['completeBundle'] ?? true)) $mapping['warnings'][] = 'Обработка остановлена на установленном пределе окон; часть источников не проверена.';
        return $mapping;
    }

    /** Flatten OCR blocks, table rows/cells and spreadsheet cells without dropping their stable IDs. */
    private function sourceUnits(array $sources): array
    {
        $units = []; $ids = []; $classifiers = new \Customs\Domain\Classifiers();
        foreach ($sources as $source) {
            $document = array_intersect_key($source, array_flip(['documentId', 'name', 'documentKind', 'classifierVersion', 'sourceRole', 'allowsNewGoods']));
            if (is_string($source['documentKind'] ?? null)) $document['documentKindName'] = $classifiers->document($source['documentKind'])['name'] ?? null;
            foreach ($source['pages'] ?? [] as $page) {
                foreach ($page['blocks'] ?? [] as $block) {
                    if (trim((string)($block['text'] ?? '')) === '' || !isset($block['sourceId'])) continue;
                    $units[] = [...$document, 'kind' => 'ocr_block', 'sourceId' => $block['sourceId'], 'page' => $page['page'], 'language' => $page['language'] ?? null, 'text' => $block['text'], 'bbox' => $block['bbox'] ?? null];
                    $ids[$block['sourceId']] = true;
                }
                foreach ($page['tables'] ?? [] as $table) foreach ($table['rows'] ?? [] as $row) {
                    $cells = [];
                    foreach ($row['cells'] ?? [] as $cell) {
                        if (!isset($cell['sourceId'])) continue;
                        $cells[] = ['column' => $cell['column'], 'kind' => $cell['kind'] ?? 'data', 'sourceId' => $cell['sourceId'], 'text' => $cell['text']];
                        $ids[$cell['sourceId']] = true;
                    }
                    if ($cells === [] || !isset($row['sourceId'])) continue;
                    $units[] = [...$document, 'kind' => 'table_row', 'sourceId' => $row['sourceId'], 'page' => $page['page'], 'language' => $table['language'] ?? $page['language'] ?? null, 'tableId' => $table['id'], 'row' => $row['row'], 'bbox' => $table['bbox'] ?? null, 'cells' => $cells];
                    $ids[$row['sourceId']] = true;
                }
            }
            foreach ($source['sheets'] ?? [] as $sheet) foreach ($sheet['cells'] ?? [] as $address => $cell) {
                if (($cell['value'] ?? null) === null || $cell['value'] === '' || !isset($cell['sourceId'])) continue;
                $units[] = [...$document, 'kind' => 'spreadsheet_cell', 'sourceId' => $cell['sourceId'], 'sheet' => $sheet['name'], 'cell' => (string)$address, 'language' => $sheet['language'] ?? null, 'text' => (string)$cell['value']];
                $ids[$cell['sourceId']] = true;
            }
        }
        $priorityTerms = [];
        foreach ($this->contract->positions() as $position) foreach ($position['priorities'] as $rank => $priority) {
            if (is_string($priority) && trim($priority) !== '') $priorityTerms[] = ['text' => self::normalizeText($priority), 'rank' => $rank];
        }
        $sequence = 0;
        foreach ($units as &$unit) { $unit['_priorityScore'] = $this->priorityScore($unit, $priorityTerms); $unit['_sequence'] = $sequence++; }
        unset($unit);
        usort($units, static fn(array $a, array $b): int => [$a['_priorityScore'], $a['_sequence']] <=> [$b['_priorityScore'], $b['_sequence']]);
        foreach ($units as &$unit) { unset($unit['_priorityScore'], $unit['_sequence']); }
        unset($unit);
        return [$units, $ids];
    }

    private function priorityScore(array $unit, array $priorities): int
    {
        $label = self::normalizeText((string)($unit['documentKindName'] ?? ''));
        if ($label === '') return 1000;
        $rankTotal = 0; $matches = 0;
        foreach ($priorities as $priority) if (str_contains($label, $priority['text'])) { $rankTotal += $priority['rank']; $matches++; }
        return $matches === 0 ? 1000 : (int)round(($rankTotal / $matches) * 100);
    }

    private static function normalizeText(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    }

    /** Validate citations and searched-source references against the server-side manifest. */
    private function verifyEvidence(array $mapping, array $sources, array $knownIds): void
    {
        $index = new SourceIndex($sources);
        $walk = function (mixed $value, array $path = []) use (&$walk, $index, $knownIds): void {
            if (!is_array($value)) return;
            if (isset($value['sourceId'], $value['quote'])) {
                if (!isset($knownIds[$value['sourceId']])) throw new ApiError('EVIDENCE_INVALID', 'Сопоставление сослалось на источник вне текущего комплекта.', 502, ['dataPath' => $path]);
                try { $index->verify($value); }
                catch (ApiError $error) { throw new ApiError('EVIDENCE_INVALID', $error->getMessage(), 502, ['dataPath' => $path]); }
                return;
            }
            foreach ($value as $key => $child) {
                if (in_array($key, ['searchedSourceIds', 'sourceIds'], true) && is_array($child))
                    foreach ($child as $indexInList => $sourceId) if (!is_string($sourceId) || !isset($knownIds[$sourceId])) throw new ApiError('EVIDENCE_INVALID', 'Сопоставление указало неизвестный источник.', 502, ['dataPath' => [...$path, $key, $indexInList]]);
                $walk($child, [...$path, $key]);
            }
        };
        $walk($mapping);
    }
}
