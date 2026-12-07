<?php
declare(strict_types=1);

use Customs\AI\MistralClient;
use Customs\AI\Pipeline;
use Customs\Config;
use Customs\Documents\Intake;
use Customs\Documents\Uploads;
use Customs\FieldMapping\OcrAssembler;
use Customs\Storage\SessionStore;

final class IntakeScriptedProvider implements Customs\FieldMapping\MappingProvider
{
    public int $calls = 0;
    public function __construct(private readonly array $reply) {}
    public function name(): string { return 'scripted'; }
    public function model(): string { return 'scripted-model'; }
    public function complete(string $system, string $user): array { $this->calls++; return ['json' => $this->reply, 'usage' => [], 'model' => 'scripted-model']; }
}

final class IntakeTextOcr implements Customs\AI\OcrProvider
{
    public function name(): string { return 'fake'; }
    public function model(): string { return 'fake-ocr'; }
    public function recognizeBatch(array $requests, string $directory, callable $complete): void
    {
        foreach ($requests as $id => $request) $complete((string) $id, ['pages' => array_map(static fn(int $index): array => ['index' => $index, 'markdown' => 'AIR WAYBILL No 777-123'], $request['pages']), 'model' => 'fake-ocr'], null);
    }
}

const INTAKE_BUNDLE_PAGES = [
    'CONTRACT No C-1 dated 2026-01-05 between Seller and Buyer',
    'INVOICE No INV-7 date 2026-02-01 goods list',
    'continuation of invoice table total 100',
    'PACKING LIST No PL-7',
    'CMR No 555 consignment note',
];

/** A recognized five-page bundle (contract, two-page invoice, packing list, CMR) with its OCR cache. */
function intakeBundleSession(): array
{
    $config = new Config(['runtime_dir' => sys_get_temp_dir() . '/customs-intake-' . bin2hex(random_bytes(8)), 'mistral_api_key' => 'test-placeholder']);
    $store = new SessionStore($config);
    $id = $store->create()['state']['id'];
    $directory = $store->directory($id);
    $fileId = str_repeat('b', 32);
    $bytes = 'bundle pdf';
    file_put_contents($directory . '/documents/' . $fileId . '.pdf', $bytes);
    $pages = array_map(static fn(string $text, int $index): array => ['page' => $index + 1, 'blocks' => [['id' => 'p' . ($index + 1) . '-b0', 'text' => $text]]], INTAKE_BUNDLE_PAGES, array_keys(INTAKE_BUNDLE_PAGES));
    file_put_contents($directory . '/ocr/' . $fileId . '-fixture.json', json_encode(['sourceHash' => hash('sha256', $bytes), 'ocrModel' => $config->get('ocr_model'), 'result' => ['kind' => 'document', 'pages' => $pages, 'sheets' => []]], JSON_THROW_ON_ERROR));
    $store->mutate($id, 0, static function (array $state) use ($fileId, $bytes): array {
        $state['documents'][$fileId] = ['id' => $fileId, 'name' => 'Комплект.pdf', 'mime' => 'application/pdf', 'size' => strlen($bytes), 'pages' => 5, 'status' => 'recognized', 'extension' => 'pdf', 'storageName' => $fileId . '.pdf', 'hash' => hash('sha256', $bytes), 'documentKind' => null, 'classifierVersion' => null, 'groupId' => null, 'error' => null];
        $state['phase'] = 'recognizing';
        return $state;
    }, false);
    return [$config, $store, $id, $fileId];
}

function intakeDrain(Pipeline $pipeline, SessionStore $store, string $id): array
{
    for ($i = 0; $i < 10; $i++) {
        $pipeline->tick(100, $id);
        $state = $store->read($id);
        if (!array_filter($state['jobs'], static fn(array $job): bool => in_array($job['status'], ['queued', 'running'], true))) return $state;
    }
    return $store->read($id);
}

function intakeMappingReply(): array
{
    $record = static fn(string $file, string $number, ?string $date, int $page): array => ['fileName' => $file, 'number' => $number, 'numberQuote' => 'No ' . $number, 'date' => $date, 'dateQuote' => $date, 'page' => $page];
    return ['goodsLines' => [], 'candidates' => [], 'documentRecords' => [
        $record('Комплект.pdf, стр. 1', 'C-1', '2026-01-05', 1),
        $record('Комплект.pdf, стр. 2–3', 'INV-7', '2026-02-01', 2),
        $record('Комплект.pdf, стр. 4', 'PL-7', null, 4),
        $record('Комплект.pdf, стр. 5', '555', null, 5),
        $record('авиа.pdf', '777-123', null, 1),
    ]];
}

test('a bundle is split by the intake request, mapped by document and lands on the documents step', function (): void {
    [$config, $store, $id, $fileId] = intakeBundleSession();
    $intake = new IntakeScriptedProvider(['documents' => [
        ['file' => 'F1', 'fromPage' => 1, 'toPage' => 1, 'code' => '03011'],
        ['file' => 'F1', 'fromPage' => 2, 'toPage' => 3, 'code' => '04021'],
        ['file' => 'F1', 'fromPage' => 4, 'toPage' => 4, 'code' => '04131'],
        ['file' => 'F1', 'fromPage' => 5, 'toPage' => 5, 'code' => '02015'],
    ]]);
    $mapping = new IntakeScriptedProvider(intakeMappingReply());
    $pipeline = new Pipeline($config, $store, new MistralClient($config), new IntakeTextOcr(), $mapping, $intake);
    $pipeline->start($id, true, true);
    $state = intakeDrain($pipeline, $store, $id);
    same([1, 1, 'documents', false], [$intake->calls, $mapping->calls, $state['phase'], $state['intake']['pending']]);
    $blocks = Intake::activeBlocks($state);
    same(['03011', '04021', '04131', '02015'], array_column($blocks, 'code'));
    $ocr = OcrAssembler::read($store->directory($id));
    same(['Комплект.pdf, стр. 1', 'Комплект.pdf, стр. 2–3', 'Комплект.pdf, стр. 4', 'Комплект.pdf, стр. 5'], array_column($ocr['documents'], 'fileName'));
    same([2, 3], array_column($ocr['documents'][1]['pages'], 'page'));
    same(array_map(Intake::recordId(...), array_column($blocks, 'id')), array_column($state['draft']['documents'], 'id'));
    same(['C-1', 'INV-7', 'PL-7', '555'], array_column($state['draft']['documents'], 'number'));
    same([[$fileId], [$fileId], [$fileId], [$fileId]], array_column($state['draft']['documents'], 'documentIds'));
    $view = $store->publicView($state);
    same(['Комплект.pdf, стр. 2–3', 'Счет-фактура (инвойс) к договору'], [$view['intake']['blocks'][1]['label'], $view['intake']['blocks'][1]['name']]);
    $pipeline->tick(100, $id);
    same(1, $mapping->calls, 'the documents step does not map again by itself');
});

test('deleting a document and attaching a file re-runs on "Далее": other blocks stay, a manual date survives, no new split', function (): void {
    [$config, $store, $id, $fileId] = intakeBundleSession();
    $intake = new IntakeScriptedProvider(['documents' => [
        ['file' => 'F1', 'fromPage' => 1, 'toPage' => 1, 'code' => '03011'],
        ['file' => 'F1', 'fromPage' => 2, 'toPage' => 3, 'code' => '04021'],
        ['file' => 'F1', 'fromPage' => 4, 'toPage' => 4, 'code' => '04131'],
        ['file' => 'F1', 'fromPage' => 5, 'toPage' => 5, 'code' => '02015'],
    ]]);
    $mapping = new IntakeScriptedProvider(intakeMappingReply());
    $pipeline = new Pipeline($config, $store, new MistralClient($config), new IntakeTextOcr(), $mapping, $intake);
    $pipeline->start($id, true, true);
    $state = intakeDrain($pipeline, $store, $id);
    [$contract, $invoice, $packing, $cmr] = Intake::activeBlocks($state);

    $next = $pipeline->next($id);
    same('reviewing', $next['phase'], 'without changes "Далее" opens the review');
    $store->mutate($id, null, function (array $state): array { $state['phase'] = 'documents'; return $state; }, false);

    $invoiceRecord = Intake::recordId($invoice['id']);
    $state = $store->mutate($id, null, function (array $state) use ($invoiceRecord): array {
        foreach ($state['draft']['documents'] as &$row) if ($row['id'] === $invoiceRecord) $row['date'] = '2026-03-03';
        unset($row);
        $state['draft']['fieldStates']['document/' . $invoiceRecord . '/date'] = ['status' => 'manual', 'candidateId' => null, 'evidenceIds' => []];
        return $state;
    });
    same('documents', $state['phase'], 'editing a number or a date keeps the documents step');
    same(false, $state['intake']['pending'], 'editing alone does not ask for another run');
    $uploads = new Uploads($config, $store);
    $state = $uploads->removeBlock($id, $packing['id'], $state['dataRevision']);
    same([$fileId], array_keys($state['documents']), 'the bundle file stays while it has listed documents');
    $state = $uploads->addFromPath($id, dirname(__DIR__, 2) . '/reference/source-documents/example2/авиа.pdf', 'авиа.pdf', $state['dataRevision'], false, '02017');
    same(['documents', true], [$state['phase'], $state['intake']['pending']]);

    $pipeline->next($id);
    $state = intakeDrain($pipeline, $store, $id);
    same([1, 2, 'documents', false], [$intake->calls, $mapping->calls, $state['phase'], $state['intake']['pending']]);
    $blocks = Intake::activeBlocks($state);
    same([$contract['id'], $invoice['id'], $cmr['id']], array_slice(array_column($blocks, 'id'), 0, 3));
    same(['03011', '04021', '02015', '02017'], array_column($blocks, 'code'));
    $records = array_column($state['draft']['documents'], null, 'id');
    truth(!isset($records[Intake::recordId($packing['id'])]), 'the deleted document has no graph 44 record');
    same('2026-03-03', $records[$invoiceRecord]['date']);
    same('777-123', $records[Intake::recordId($blocks[3]['id'])]['number']);
    same('reviewing', $pipeline->next($id)['phase']);
});
