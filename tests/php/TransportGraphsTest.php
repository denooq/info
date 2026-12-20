<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Draft;
use Customs\Domain\GraphDefaults;
use Customs\Domain\GraphEdits;
use Customs\Domain\Registry;

test('graph 17/17а (DT-17 §8): KZ by default for import, the user may choose another country', function (): void {
    $s = completeDraftState();
    unset($s['draft']['fieldStates']['declaration/_/destinationCountry']);
    $s['draft']['declaration']['destinationCountry'] = null;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same('KZ', $s['draft']['declaration']['destinationCountry']);
    $s = (new Draft(new Registry()))->edit($s, 'declaration.destinationCountry', null, 'KG');
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same('KG', $s['draft']['declaration']['destinationCountry']);
});

test('graph 29 (DT-29 §8): offices chosen in the lookup, one point per line; the first point fills the office fields', function (): void {
    $s = completeDraftState();
    $s = (new GraphEdits())->edit($s, '29', null, "55301; KZ; Т/П «ЖЕТІСУ» (39855301)\n50404; KZ; Т/П «ХРОМТАУ» (39850404)");
    same(['55301', 'KZ', 'Т/П «ЖЕТІСУ» (39855301)'], [$s['draft']['declaration']['borderOfficeCode'], $s['draft']['declaration']['borderOfficeCountry'], $s['draft']['declaration']['borderOfficeName']]);
    same('manual', $s['draft']['fieldStates']['declaration/_/borderOfficeCode']['status']);
    same(2, count(explode("\n", $s['draft']['graphTexts']['graph/29/_']['value'])));
});

test('XML: a foreign AEO number in graph 2 and several points of graph 29 have no branch in the sample XML', function (): void {
    $s = completeDraftState();
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $xml = new Customs\Export\XmlProfiles();
    $xml->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]);
    $s['draft']['graphTexts']['graph/2/_'] = ['value' => "SUPPLIER-1 CO., LTD.\n№ CN-AEO-0001", 'status' => 'manual', 'evidenceIds' => []];
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => $xml->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]));
    unset($s['draft']['graphTexts']['graph/2/_']);
    $s = (new GraphEdits())->edit($s, '29', null, "55301; KZ; Т/П «ЖЕТІСУ» (39855301)\n50404; KZ; Т/П «ХРОМТАУ» (39850404)");
    errorCode('XML_BRANCH_UNSUPPORTED', fn() => $xml->requireSupported(['data' => ['draft' => $s['draft'], 'calculation' => $calculation]]));
});
