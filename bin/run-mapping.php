<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';

use Customs\AI\MistralClient;
use Customs\AI\Ocr;
use Customs\Config;
use Customs\Documents\Intake;
use Customs\Documents\Uploads;
use Customs\FieldMapping\FieldMappingRun;
use Customs\FieldMapping\IntakeClassifier;
use Customs\FieldMapping\MistralMappingProvider;
use Customs\FieldMapping\OcrAssembler;
use Customs\Jobs\Queue;
use Customs\Storage\SessionStore;

// Usage: php bin/run-mapping.php <files-dir> <out-dir> [--label=<name>] [--intake-model=<model>] [--mapping-model=<model>] [--reasoning=low|medium|high]
// The first run recognizes the files once and keeps the OCR session in <out-dir>/.runtime; every run then splits,
// classifies and maps that OCR with the current code and writes <out-dir>/<label>/{mapping.json,intake.json,timings.json}.
$options = [];
$positional = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.*)$/D', $argument, $m)) $options[$m[1]] = $m[2]; else $positional[] = $argument;
}
[$filesDir, $outDir] = $positional + [null, null];
if ($filesDir === null || $outDir === null || !is_dir($filesDir)) {
    fwrite(STDERR, "Usage: php bin/run-mapping.php <files-dir> <out-dir> [--label=<name>] [--intake-model=<model>] [--mapping-model=<model>] [--reasoning=low|medium|high]\n");
    exit(2);
}
$label = preg_replace('/[^a-z0-9._-]/i', '-', $options['label'] ?? 'run');
$runtime = rtrim($outDir, '/\\') . '/.runtime';
if (!is_dir($runtime) && !mkdir($runtime, 0700, true)) { fwrite(STDERR, "Cannot create $runtime\n"); exit(1); }

$localPath = getenv('CUSTOMS_CONFIG_FILE') ?: dirname(__DIR__) . '/config/local.php';
$values = is_file($localPath) ? require $localPath : [];
if (getenv('MISTRAL_API_KEY')) $values['mistral_api_key'] = getenv('MISTRAL_API_KEY');
$values = array_replace($values, ['runtime_dir' => realpath($runtime), 'session_ttl' => 30 * 86400]);
if (isset($options['mapping-model'])) $values['field_mapping_model'] = $options['mapping-model'];
if (isset($options['reasoning'])) $values['field_mapping_reasoning_effort'] = $options['reasoning'];
$config = new Config($values);
$store = new SessionStore($config);
$client = new MistralClient($config);
$timings = [];

// 1. OCR once per document set.
$sessionFile = $runtime . '/session-id.txt';
if (!is_file($sessionFile)) {
    $started = microtime(true);
    $state = $store->create()['state'];
    $id = $state['id'];
    $files = array_values(array_filter(scandir($filesDir), static fn(string $name): bool => is_file($filesDir . '/' . $name) && !str_ends_with(strtolower($name), '.json')));
    foreach ($files as $name) $state = (new Uploads($config, $store))->addFromPath($id, $filesDir . '/' . $name, $name, $state['dataRevision']);
    $ocr = new Ocr($config, $client);
    $queue = new Queue($config, $store);
    foreach ($state['documents'] as $document) {
        $step = $document['extension'] === 'xlsx' ? $document['pages'] : Ocr::CHUNK_PAGES;
        for ($start = 0; $start < $document['pages']; $start += $step) $queue->enqueue($id, 'ocr', $document['id'], false, $start);
    }
    $handlers = ['ocr' => ['run' => $ocr->run(...), 'runBatch' => $ocr->runBatch(...), 'apply' => $ocr->apply(...)]];
    for ($round = 0; $round < 40; $round++) {
        $queue->tick($handlers, 100, 150, $id);
        $state = $store->read($id);
        $open = array_filter($state['jobs'], static fn(array $job): bool => in_array($job['status'], ['queued', 'running'], true));
        if ($open === []) break;
        sleep(2);
    }
    file_put_contents($sessionFile, $id);
    $timings['ocr'] = round(microtime(true) - $started, 1);
    file_put_contents($runtime . '/ocr-timings.json', json_encode($timings, JSON_PRETTY_PRINT));
}
$id = trim((string) file_get_contents($sessionFile));
$directory = $store->directory($id);
$state = json_decode((string) file_get_contents($directory . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
$timings += json_decode((string) @file_get_contents($runtime . '/ocr-timings.json'), true) ?: [];
foreach ($state['documents'] as $document) fwrite(STDERR, sprintf("%s: %s\n", $document['name'], $document['status']));

// 2. Split and classify every file afresh, as the first run of a new upload does.
$state['intake'] = Intake::empty();
$intakeConfig = isset($options['intake-model']) ? new Config(array_replace($values, ['field_mapping_model' => $options['intake-model']])) : $config;
$intakeProvider = MistralMappingProvider::fromConfig($intakeConfig, new MistralClient($intakeConfig));
$files = [];
$assembler = new OcrAssembler($config);
foreach (Intake::unclassifiedFiles($state) as $fileId) {
    $document = $state['documents'][$fileId];
    $pages = $document['status'] === 'recognized' ? $assembler->filePages($document, $directory)['pages'] : [];
    $files[] = ['fileId' => $fileId, 'fileName' => $document['name'], 'pageCount' => max(1, (int) $document['pages'], ...array_column($pages, 'page')), 'pages' => $pages];
}
$started = microtime(true);
$intake = (new IntakeClassifier($intakeProvider))->classify($files);
$timings['intake'] = round(microtime(true) - $started, 1);
$timings['intakeModel'] = $intake['model'];
$timings['intakeUsage'] = $intake['usage'];
foreach ($intake['segments'] as $fileId => $segments) $state = Intake::withClassification($state, (string) $fileId, $segments);

// 3. Field mapping with the current prompt and verifier.
$started = microtime(true);
$mapping = (new FieldMappingRun($config, MistralMappingProvider::fromConfig($config, $client)))->execute($state, $directory, date('Y-m-d'));
$timings['mapping'] = round(microtime(true) - $started, 1);
$timings['mappingModel'] = $mapping['model'] ?? null;
$timings['mappingUsage'] = $mapping['usage'] ?? [];
$timings['promptVersion'] = $mapping['promptVersion'] ?? null;

$target = rtrim($outDir, '/\\') . '/' . $label;
if (!is_dir($target)) mkdir($target, 0700, true);
$segments = [];
foreach ($intake['segments'] as $fileId => $list) $segments[$state['documents'][$fileId]['name']] = $list;
OcrAssembler::writeJson($target . '/mapping.json', $mapping);
OcrAssembler::writeJson($target . '/intake.json', $segments);
OcrAssembler::writeJson($target . '/timings.json', $timings);
echo json_encode($timings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit(($mapping['error'] ?? null) === null ? 0 : 1);
