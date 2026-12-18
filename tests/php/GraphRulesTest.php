<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;

/** Rules of the production graph cards (dt40-align-with-prod). */

test('graph 16 is computed from graph 34: one country, РАЗНЫЕ, НЕИЗВЕСТНО, waiting for unparsed goods', function (): void {
    same(['code' => 'CN', 'name' => 'КИТАЙ'], CompactGraphs::originSummary([['originCountry' => 'CN'], ['originCountry' => 'CN']]));
    same(['code' => null, 'name' => 'РАЗНЫЕ'], CompactGraphs::originSummary([['originCountry' => 'CN'], ['originCountry' => 'DE']]));
    same(['code' => null, 'name' => 'НЕИЗВЕСТНО'], CompactGraphs::originSummary([['originCountry' => 'НЕИЗВЕСТНО'], ['originCountry' => '00']]));
    same(['code' => null, 'name' => 'РАЗНЫЕ'], CompactGraphs::originSummary([['originCountry' => 'НЕИЗВЕСТНО'], ['originCountry' => 'CN']]));
    same(null, CompactGraphs::originSummary([['originCountry' => 'CN'], ['originCountry' => null]]));
    same(null, CompactGraphs::originSummary([]));
});

test('graph 16 is stored, printed and never requested from the documents', function (): void {
    $s = completeDraftState();
    $s['draft']['goods'][0]['originCountry'] = 'CN';
    $draft = Customs\Domain\GraphDefaults::apply($s['draft']);
    same('CN', $draft['declaration']['originCountry']);
    $targets = array_filter((new Customs\FieldMapping\FieldCatalog())->targets(), static fn(array $t): bool => $t['graphId'] === '16');
    same([], array_values($targets));
});

test('VAL-16-03: no goods item has an origin', function (): void {
    $s = completeDraftState();
    foreach ($s['draft']['goods'] as $i => $g) $s['draft']['goods'][$i]['originCountry'] = null;
    $codes = array_column((new Customs\Domain\ReviewValidator())->validate($s)['errors'], 'code');
    truth(in_array('ORIGIN_REQUIRED', $codes, true), implode(',', $codes));
});
