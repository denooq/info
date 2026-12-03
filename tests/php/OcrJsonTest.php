<?php
declare(strict_types=1);

use Customs\AI\Ocr;
use Customs\AI\OcrProvider;
use Customs\Config;
use Customs\Documents\Uploads;
use Customs\FieldMapping\OcrAssembler;
use Customs\Jobs\Queue;
use Customs\Storage\SessionStore;

final class FakeOcrProvider implements OcrProvider
{
    public int $calls = 0;
    /** @param array<int, string> $markdownByIndex zero-based page index => markdown */
    public function __construct(private readonly array $markdownByIndex = [], private readonly array $tablesByIndex = []) {}
    public function name(): string { return 'fake'; }
    public function model(): string { return 'fake-ocr-1'; }
    public function recognizeBatch(array $requests, string $directory, callable $complete): void
    {
        foreach ($requests as $id => $request) {
            $this->calls++;
            $pages = array_map(fn(int $index): array => ['index' => $index, 'markdown' => $this->markdownByIndex[$index] ?? 'Page ' . ($index + 1), 'tables' => $this->tablesByIndex[$index] ?? []], $request['pages']);
            $complete((string) $id, ['pages' => $pages, 'model' => 'fake-ocr-1', 'usage_info' => ['pages_processed' => count($pages)]], null);
        }
    }
}

/** @return array{0: Config, 1: SessionStore, 2: string} */
function ocrJsonSession(): array
{
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-test-' . bin2hex(random_bytes(8)), 'mistral_api_key' => 'test-placeholder']);
    $store = new SessionStore($config);
    return [$config, $store, $store->create()['state']['id']];
}

function ocrJsonUpload(Config $config, SessionStore $store, string $sessionId, string $path, string $name, ?string $code): string
{
    $before = array_keys($store->read($sessionId)['documents']);
    $state = (new Uploads($config, $store))->addFromPath($sessionId, $path, $name, $store->read($sessionId)['dataRevision']);
    $documentId = array_values(array_diff(array_keys($state['documents']), $before))[0];
    $store->mutate($sessionId, null, function (array $current) use ($documentId, $code): array {
        $current['documents'][$documentId]['documentKind'] = $code;
        return $current;
    });
    return $documentId;
}

function ocrJsonRecognize(Config $config, SessionStore $store, string $sessionId, OcrProvider $provider): void
{
    $queue = new Queue($config, $store);
    foreach ($store->read($sessionId)['documents'] as $document) {
        $step = $document['extension'] === 'xlsx' ? $document['pages'] : Ocr::CHUNK_PAGES;
        for ($start = 0; $start < $document['pages']; $start += $step) $queue->enqueue($sessionId, 'ocr', $document['id'], false, $start);
    }
    $ocr = new Ocr($config, $provider);
    for ($i = 0; $i < 5; $i++) $queue->tick(['ocr' => ['run' => $ocr->run(...), 'runBatch' => $ocr->runBatch(...), 'apply' => $ocr->apply(...)]]);
}

$corpus = dirname(__DIR__, 2) . '/reference/source-documents/example3-sd20260995';

test('Ocr runs through an injected OcrProvider and records the provider in the cache', function () use ($corpus): void {
    [$config, $store, $id] = ocrJsonSession();
    $documentId = ocrJsonUpload($config, $store, $id, $corpus . '/11004-Доверенность для Ирины.pdf', '11004-Доверенность.pdf', '11004');
    $provider = new FakeOcrProvider([0 => 'ДОВЕРЕННОСТЬ № 3']);
    ocrJsonRecognize($config, $store, $id, $provider);
    same(1, $provider->calls);
    same('recognized', $store->read($id)['documents'][$documentId]['status']);
    $cache = json_decode((string) file_get_contents(glob($store->directory($id) . '/ocr/' . $documentId . '-*.json')[0]), true);
    same('fake', $cache['ocrProvider']);
    same('ДОВЕРЕННОСТЬ № 3', $cache['result']['raw']['pages'][0]['markdown']);
});

test('ocr.json lists every file with code, name, full page text, tables, blank pages, spreadsheets and failures', function () use ($corpus): void {
    [$config, $store, $id] = ocrJsonSession();
    $pdf = ocrJsonUpload($config, $store, $id, $corpus . '/11002-ДОГОВОР GEOFIX.PDF', '11002-ДОГОВОР GEOFIX.PDF', '11002');
    $xlsx = ocrJsonUpload($config, $store, $id, dirname(__DIR__, 2) . '/reference/source-documents/example2/2601011274.xlsx', 'invoice.xlsx', '04021');
    $failed = ocrJsonUpload($config, $store, $id, $corpus . '/04023-SWIFT.pdf', '04023-SWIFT.pdf', '04023');
    $provider = new FakeOcrProvider(
        [0 => "Договор № 166А/2025/0008\n\n[tbl-0.html](tbl-0.html)", 1 => '', 2 => 'Реквизиты сторон'],
        [0 => [['id' => 'tbl-0.html', 'content' => '<table><tr><th>Пункт</th><th>Текст</th></tr><tr><td>1.1</td><td>Предмет договора</td></tr></table>']]],
    );
    $store->mutate($id, null, function (array $current) use ($failed): array {
        $current['documents'][$failed]['status'] = 'error';
        $current['documents'][$failed]['error'] = ['code' => 'OCR_PROVIDER', 'message' => 'Сервис OCR недоступен.', 'details' => ['secret' => 'x']];
        return $current;
    });
    $queue = new Queue($config, $store);
    $queue->enqueue($id, 'ocr', $pdf, false, 0);
    $queue->enqueue($id, 'ocr', $xlsx, false, 0);
    $ocr = new Ocr($config, $provider);
    for ($i = 0; $i < 3; $i++) $queue->tick(['ocr' => ['run' => $ocr->run(...), 'runBatch' => $ocr->runBatch(...), 'apply' => $ocr->apply(...)]]);

    $result = (new OcrAssembler($config))->write($store->read($id), $store->directory($id));
    same('ocr-v1', $result['version']);
    same(3, count($result['documents']));
    [$contract, $sheet, $swift] = $result['documents'];

    same(['11002', '11002-ДОГОВОР GEOFIX.PDF', 'recognized', 'fake', 'fake-ocr-1'], [$contract['documentCode'], $contract['fileName'], $contract['status'], $contract['provider'], $contract['model']]);
    truth(is_string($contract['documentName']) && $contract['documentName'] !== '', 'Classifier name expected');
    same([1, 2, 3], array_column($contract['pages'], 'page'));
    same("Договор № 166А/2025/0008\n\n| Пункт | Текст |\n| 1.1 | Предмет договора |", $contract['pages'][0]['text']);
    same(['', true], [$contract['pages'][1]['text'], $contract['pages'][1]['needsReview']]);
    same(false, $contract['pages'][2]['needsReview']);

    same(['04021', 'recognized', 'programmatic-xlsx'], [$sheet['documentCode'], $sheet['status'], $sheet['provider']]);
    truth(count($sheet['pages']) >= 1 && str_contains($sheet['pages'][0]['text'], '|'), 'Spreadsheet rows expected');

    same(['04023', 'failed', ['code' => 'OCR_PROVIDER', 'message' => 'Сервис OCR недоступен.'], []], [$swift['documentCode'], $swift['status'], $swift['error'], $swift['pages']]);

    same($result, OcrAssembler::read($store->directory($id)));
});

test('GET /api/session/ocr.json returns the owner\'s OCR text; other sessions and /api/session never expose it', function () use ($corpus): void {
    [$config, $store, $id] = ocrJsonSession();
    $session = $store->create();
    $id = $session['state']['id'];
    $documentId = ocrJsonUpload($config, $store, $id, $corpus . '/04021-ИНВОЙС.pdf', '04021-ИНВОЙС.pdf', '04021');
    $application = new Customs\Http\Application($config, $store);
    $previous = $_COOKIE['customs_session'] ?? null;
    try {
        $_COOKIE['customs_session'] = $session['token'];
        $pending = $application->handle('GET', '/api/session/ocr.json');
        same(['04021', 'pending', []], [$pending['documents'][0]['documentCode'], $pending['documents'][0]['status'], $pending['documents'][0]['pages']]);

        ocrJsonRecognize($config, $store, $id, new FakeOcrProvider([0 => 'Invoice SD20260995 SECRET-LINE']));
        $ready = $application->handle('GET', '/api/session/ocr.json');
        same($documentId, $ready['documents'][0]['documentId']);
        same('Invoice SD20260995 SECRET-LINE', $ready['documents'][0]['pages'][0]['text']);
        $reporting = error_reporting(0);
        try { $view = $application->handle('GET', '/api/session'); } finally { error_reporting($reporting); }
        truth(!str_contains(json_encode($view, JSON_UNESCAPED_UNICODE), 'SECRET-LINE'), '/api/session must not contain OCR text');

        $_COOKIE['customs_session'] = $store->create()['token'];
        same([], $application->handle('GET', '/api/session/ocr.json')['documents']);
        unset($_COOKIE['customs_session']);
        errorCode('SESSION_REQUIRED', fn() => $application->handle('GET', '/api/session/ocr.json'));
    } finally {
        if ($previous === null) unset($_COOKIE['customs_session']); else $_COOKIE['customs_session'] = $previous;
    }
});

test('docs/document-ocr.md example has exactly the structure OcrAssembler produces', function () use ($corpus): void {
    $markdown = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/document-ocr.md');
    preg_match('/```json\r?\n(.*?)\r?\n```/s', $markdown, $match);
    $example = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    [$config, $store, $id] = ocrJsonSession();
    ocrJsonUpload($config, $store, $id, $corpus . '/11004-Доверенность для Ирины.pdf', '11004.pdf', '11004');
    ocrJsonRecognize($config, $store, $id, new FakeOcrProvider());
    $actual = (new OcrAssembler($config))->assemble($store->read($id), $store->directory($id));
    same(array_keys($actual), array_keys($example));
    same(array_keys($actual['documents'][0]), array_keys($example['documents'][0]));
    same(array_keys($actual['documents'][0]['pages'][0]), array_keys($example['documents'][0]['pages'][0]));
    same($actual['version'], $example['version']);
});
