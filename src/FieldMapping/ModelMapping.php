<?php
declare(strict_types=1);

namespace Customs\FieldMapping;

use Customs\Http\ApiError;

/**
 * Sends the document set to the mapping provider: one request when it fits the byte limit,
 * otherwise one request per graph group with the full document set in each. Never truncates documents.
 */
final class ModelMapping
{
    public function __construct(
        private readonly MappingProvider $provider,
        private readonly int $contextBytes,
        private readonly MappingRequestBuilder $builder = new MappingRequestBuilder(),
        private readonly ResponseParser $parser = new ResponseParser(),
    ) {}

    /** @return list<array{group: string, tasks: list<string>, targets: list<array>, user: string, bytes: int}> */
    public function plan(array $ocr, array $targets): array
    {
        $system = $this->builder->system();
        $whole = $this->builder->user($ocr, $targets);
        $bytes = strlen($system) + strlen($whole);
        if ($bytes <= $this->contextBytes) {
            return [['group' => 'all', 'tasks' => ['goodsLines', 'documentRecords', 'candidates'], 'targets' => $targets, 'user' => $whole, 'bytes' => $bytes]];
        }
        $plan = [];
        $sizes = ['all' => $bytes];
        foreach (MappingRequestBuilder::GROUPS as $group) {
            $groupTargets = array_values(array_filter($targets, static fn(array $target): bool => MappingRequestBuilder::group($target) === $group));
            if ($groupTargets === [] && $group !== 'declaration') continue;
            $tasks = MappingRequestBuilder::groupTasks($group);
            $user = $this->builder->user($ocr, $groupTargets, $tasks);
            $size = strlen($system) + strlen($user);
            $sizes[$group] = $size;
            $plan[] = ['group' => $group, 'tasks' => $tasks, 'targets' => $groupTargets, 'user' => $user, 'bytes' => $size];
        }
        foreach ($plan as $request) {
            if ($request['bytes'] > $this->contextBytes) {
                throw new ApiError('CONTEXT_TOO_LARGE', 'Комплект документов не помещается в контекст модели даже по группам граф.', 422, ['limitBytes' => $this->contextBytes, 'measuredBytes' => $sizes]);
            }
        }
        return $plan;
    }

    /** @return array{goodsLines: list<array>, documentRecords: list<array>, candidates: list<array>, malformed: list<array>, usage: array, model: string, provider: string, requests: list<array{group: string, bytes: int}>} */
    public function run(array $ocr, array $targets): array
    {
        $result = ['goodsLines' => [], 'documentRecords' => [], 'candidates' => [], 'malformed' => [], 'usage' => [], 'model' => $this->provider->model(), 'provider' => $this->provider->name(), 'requests' => []];
        $system = $this->builder->system();
        foreach ($this->plan($ocr, $targets) as $request) {
            $reply = $this->provider->complete($system, $request['user']);
            $parsed = $this->parser->parse($reply['json']);
            foreach ($request['tasks'] as $task) array_push($result[$task], ...$parsed[$task]);
            foreach ($parsed['malformed'] as $item) $result['malformed'][] = [...$item, 'group' => $request['group']];
            foreach ($reply['usage'] as $key => $value) if (is_int($value)) $result['usage'][$key] = ($result['usage'][$key] ?? 0) + $value;
            $result['model'] = $reply['model'];
            $result['requests'][] = ['group' => $request['group'], 'bytes' => $request['bytes']];
        }
        return $result;
    }
}
