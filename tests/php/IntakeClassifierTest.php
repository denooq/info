<?php
declare(strict_types=1);

use Customs\FieldMapping\IntakeClassifier;

function intakeFixtureFiles(): array
{
    $ocr = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
    return array_map(static fn(array $doc): array => ['fileId' => $doc['documentId'], 'fileName' => $doc['fileName'], 'pageCount' => count($doc['pages']), 'pages' => $doc['pages']], $ocr['documents']);
}

final class ScriptedIntakeProvider implements Customs\FieldMapping\MappingProvider
{
    public array $requests = [];
    public function __construct(private readonly array $reply) {}
    public function name(): string { return 'scripted'; }
    public function model(): string { return 'scripted-intake'; }
    public function complete(string $system, string $user): array { $this->requests[] = json_decode($user, true); return ['json' => $this->reply, 'usage' => ['promptTokens' => 10], 'model' => 'scripted-intake']; }
}

test('intake request carries only the beginning of each page and the selectable kind list', function (): void {
    $files = intakeFixtureFiles();
    $payload = json_decode((new IntakeClassifier())->user($files), true);
    same(count($files), count($payload['files']));
    same('F2', $payload['files'][1]['file']);
    same(5, $payload['files'][1]['pageCount']);
    foreach ($payload['files'] as $file) foreach ($file['pages'] as $page) truth(mb_strlen($page['text']) <= IntakeClassifier::PAGE_CHARS);
    truth(mb_strlen($files[1]['pages'][0]['text']) > IntakeClassifier::PAGE_CHARS, 'fixture page is longer than the limit');
    $codes = array_column($payload['kinds'], 'code');
    truth(in_array('04021', $codes, true));
    truth(!in_array('07013', $codes, true), 'unavailable kinds are not offered');
    truth(str_contains((new IntakeClassifier())->system(), 'document-intake-v1'));
});

test('a bundle of four documents is split into four ranges with their codes', function (): void {
    $files = [['fileId' => 'f1', 'fileName' => 'Комплект.pdf', 'pageCount' => 9, 'pages' => []]];
    $segments = (new IntakeClassifier())->parse(['documents' => [
        ['file' => 'F1', 'fromPage' => 6, 'toPage' => 6, 'code' => '04021'],
        ['file' => 'F1', 'fromPage' => 1, 'toPage' => 5, 'code' => '03011'],
        ['file' => 'F1', 'fromPage' => 7, 'toPage' => 7, 'code' => '04131'],
        ['file' => 'F1', 'fromPage' => 8, 'toPage' => 9, 'code' => '02015'],
    ]], $files);
    same([[1, 5, '03011'], [6, 6, '04021'], [7, 7, '04131'], [8, 9, '02015']], array_map(static fn(array $s): array => [$s['fromPage'], $s['toPage'], $s['code']], $segments['f1']));
});

test('a separate file keeps its own range; an unknown code becomes an ignored document', function (): void {
    $files = [['fileId' => 'a', 'fileName' => 'Инвойс.pdf', 'pageCount' => 1, 'pages' => []], ['fileId' => 'b', 'fileName' => 'Скан.pdf', 'pageCount' => 2, 'pages' => []]];
    $segments = (new IntakeClassifier())->parse(['documents' => [
        ['file' => 'F1', 'fromPage' => 1, 'toPage' => 1, 'code' => '04021'],
        ['file' => 'F2', 'fromPage' => 1, 'toPage' => 2, 'code' => 'CMR'],
        ['file' => 'F9', 'fromPage' => 1, 'toPage' => 1, 'code' => '04021'],
    ]], $files);
    same([['fromPage' => 1, 'toPage' => 1, 'code' => '04021']], $segments['a']);
    same([['fromPage' => 1, 'toPage' => 2, 'code' => null]], $segments['b']);
});

test('overlapping or out-of-range ranges leave the whole file without documents', function (): void {
    $files = [['fileId' => 'a', 'fileName' => 'a.pdf', 'pageCount' => 4, 'pages' => []], ['fileId' => 'b', 'fileName' => 'b.pdf', 'pageCount' => 2, 'pages' => []]];
    $segments = (new IntakeClassifier())->parse(['documents' => [
        ['file' => 'F1', 'fromPage' => 1, 'toPage' => 3, 'code' => '03011'],
        ['file' => 'F1', 'fromPage' => 3, 'toPage' => 4, 'code' => '04021'],
        ['file' => 'F2', 'fromPage' => 1, 'toPage' => 5, 'code' => '04021'],
    ]], $files);
    same([], $segments['a']);
    same([], $segments['b']);
    same(['a' => [], 'b' => []], (new IntakeClassifier())->parse(['unexpected' => true], $files));
});

test('classify sends only files with text and returns segments for every file', function (): void {
    $provider = new ScriptedIntakeProvider(['documents' => [['file' => 'F1', 'fromPage' => 1, 'toPage' => 1, 'code' => '04021']]]);
    $files = [
        ['fileId' => 'empty', 'fileName' => 'пусто.pdf', 'pageCount' => 1, 'pages' => [['page' => 1, 'text' => '  ']]],
        ['fileId' => 'inv', 'fileName' => 'Инвойс.pdf', 'pageCount' => 1, 'pages' => [['page' => 1, 'text' => 'INVOICE No 1']]],
    ];
    $result = (new IntakeClassifier($provider))->classify($files);
    same(1, count($provider->requests));
    same(['Инвойс.pdf'], array_column($provider->requests[0]['files'], 'fileName'));
    same(['empty' => [], 'inv' => [['fromPage' => 1, 'toPage' => 1, 'code' => '04021']]], $result['segments']);
    same('scripted-intake', $result['model']);
});
