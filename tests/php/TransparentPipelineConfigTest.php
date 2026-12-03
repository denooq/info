<?php
declare(strict_types=1);

use Customs\Config;
use Customs\Http\ApiError;

test('pipeline config keys have safe defaults', function (): void {
    $config = new Config();
    same('mistral', $config->get('ocr_provider'));
    same('mistral', $config->get('mapping_provider'));
    same('mistral-large-latest', $config->get('field_mapping_model'));
    same(400000, $config->get('field_mapping_context_bytes'));
    same(null, $config->get('mapping_pipeline'));
});

test('pipeline config rejects unknown providers and invalid limits', function (): void {
    foreach ([
        ['ocr_provider' => 'tesseract'],
        ['mapping_provider' => 'unknown'],
        ['field_mapping_context_bytes' => 0],
    ] as $override) {
        $rejected = false;
        try { new Config($override); } catch (ApiError $error) { $rejected = $error->errorCode === 'CONFIG_INVALID'; }
        truth($rejected, 'Expected CONFIG_INVALID for ' . json_encode($override));
    }
});

test('existing configs with a short job lease or removed legacy keys stay valid; mapping timeout is capped by the lease', function (): void {
    same(150, (new Config(['job_lease_seconds' => 180, 'mapping_model' => 'mistral-small-2603', 'mapping_max_repairs' => 2, 'mapping_pipeline' => 'v2']))->fieldMappingTimeout());
    same(300, (new Config())->fieldMappingTimeout());
});
