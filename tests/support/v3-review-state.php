<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/src/bootstrap.php';

// Second-page session filled by the v3 pipeline from the recorded SD20260995 OCR and model answer.
$root = dirname(__DIR__);
$ocr = json_decode((string) file_get_contents($root . '/fixtures/ocr-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR);
$json = json_decode((string) file_get_contents($root . '/fixtures/model-reply-sd20260995.json'), true, 512, JSON_THROW_ON_ERROR)['json'];
$model = [...(new Customs\FieldMapping\ResponseParser())->parse($json), 'usage' => [], 'model' => 'mistral-large-latest', 'provider' => 'mistral', 'requests' => []];
$mapping = (new Customs\FieldMapping\MappingAssembler())->assemble($ocr, $model, '2026-12-03');

$config = new Customs\Config(['runtime_dir' => sys_get_temp_dir() . '/customs-v3-review-' . bin2hex(random_bytes(6))]);
$store = new Customs\Storage\SessionStore($config);
$id = $store->create()['state']['id'];
$state = $store->mutate($id, null, function (array $state) use ($ocr, $mapping): array {
    $classifiers = new Customs\Domain\Classifiers();
    foreach ($ocr['documents'] as $document) {
        $group = 'kind-' . $document['documentCode'];
        $state['uploadGroups'][$group] = ['id' => $group, 'code' => $document['documentCode'], 'version' => $classifiers->version(), 'name' => $document['documentName']];
        $state['documents'][$document['documentId']] = ['id' => $document['documentId'], 'name' => $document['fileName'], 'mime' => 'application/pdf', 'size' => 1024, 'pages' => count($document['pages']), 'status' => 'recognized', 'error' => null, 'hash' => str_repeat('0', 64), 'storageName' => 'x.pdf', 'extension' => 'pdf', 'groupId' => $group, 'documentKind' => $document['documentCode'], 'classifierVersion' => $classifiers->version()];
    }
    $state = (new Customs\FieldMapping\DraftFiller())->fill($state, $mapping);
    $state['fieldMapping'] = Customs\FieldMapping\FieldMappingRun::summary($mapping);
    $state['phase'] = 'reviewing';
    return $state;
});
echo json_encode(['state' => $store->publicView($state)], JSON_UNESCAPED_UNICODE);
