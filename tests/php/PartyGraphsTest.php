<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\CompactGraphs;
use Customs\Domain\GraphRegistry;
use Customs\Domain\PartyText;
use Customs\Domain\ReviewValidator;

/** A candidate of a consignor sub-field from one document. */
function partyCandidate(array &$state, string $document, string $key, string $value): void
{
    $e = $document.'-'.$key;
    $state['evidence'][$e] = ['documentId'=>$document,'documentName'=>$document.'.pdf','page'=>1,'quote'=>$value];
    $state['candidates'][$e] = ['id'=>$e,'address'=>'party/party-consignor/'.$key,'fieldId'=>'party.'.$key,'entityId'=>'party-consignor','valid'=>true,'value'=>$value,'evidenceIds'=>[$e]];
}

/** Source conflict warnings as «address|rule|severity». */
function sourceConflicts(array $state): array
{
    return array_values(array_map(fn(array $e): string => $e['address'].'|'.($e['rule'] ?? '-').'|'.$e['severity'], array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['code'] === 'SOURCE_CONFLICT')));
}

test('graph 2 (VAL-02-02): an address without a postal code in one document is no conflict; different tax numbers are a warning', function (): void {
    $s = completeDraftState();
    $s['candidates'] = []; $s['evidence'] = [];
    partyCandidate($s, 'cmr', 'name', 'SHENZHEN XYZ TRADING CO., LTD');
    partyCandidate($s, 'cmr', 'street', 'Nanshan district, 12');
    partyCandidate($s, 'contract', 'name', 'Shenzhen XYZ Trading Co LTD');
    partyCandidate($s, 'contract', 'street', 'NANSHAN DISTRICT 12');
    partyCandidate($s, 'contract', 'postalCode', '518000');
    $graph = (new GraphRegistry())->graph('2');
    same(false, (new CompactGraphs())->sourceConflict($s, $graph));
    same([], sourceConflicts($s));
    partyCandidate($s, 'cmr', 'taxId', '123456789012');
    partyCandidate($s, 'contract', 'taxId', '987654321098');
    same(true, (new CompactGraphs())->sourceConflict($s, $graph));
    same(['graph/2/_|VAL-02-02|warning'], sourceConflicts($s));
});

test('graph 2 (g2_2): a foreign AEO number written as its own line prints after «№» in the corner, not in the text', function (): void {
    same(['SUPPLIER-1 CO., LTD.'."\n".'CN, SHENZHEN', 'CN-AEO-0001'], PartyText::foreignAeo("SUPPLIER-1 CO., LTD.\n№ CN-AEO-0001\nCN, SHENZHEN"));
    same(['SUPPLIER-1 CO., LTD.', 'AB123'], PartyText::foreignAeo("SUPPLIER-1 CO., LTD.\nУЭО: AB123"));
    same(['SUPPLIER-1 CO., LTD., № 5 street', null], PartyText::foreignAeo('SUPPLIER-1 CO., LTD., № 5 street'));
    $s = completeDraftState();
    $s['draft']['graphTexts']['graph/2/_'] = ['value'=>"SUPPLIER-1 CO., LTD.\n№ CN-AEO-0001",'status'=>'manual','evidenceIds'=>[]];
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Customs\Domain\Calculator())->calculate($s);
    $print = new Customs\Export\DeclarationPrint();
    $model = $print->model([...$s, 'calculation' => [...$s['calculation'], 'consistent' => true]]);
    same(['SUPPLIER-1 CO., LTD.', 'CN-AEO-0001'], [$model['consignor'], $model['consignorAeo']]);
    truth(str_contains(implode('', $print->pages($model)), '<div class="corner">№ CN-AEO-0001</div>'));
});

test('examples of group 4 (EX-02-01, EX-08-01, EX-09-01, EX-14-01 in the MVP variant): printed party graphs', function (): void {
    $s = completeDraftState();
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Customs\Domain\Calculator())->calculate($s);
    $model = (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$s['calculation'], 'consistent' => true]]);
    truth($model['consignor'] !== '');
    same('', $model['consignorAeo']);
    foreach (['consignee', 'financial', 'declarant'] as $key) truth($model[$key] !== '', $key);
});

test('examples check (task 4.5): Kazakhstan persons of graphs 8, 9, 14 get the short legal form; a tax number loses its label', function (): void {
    foreach ([
        'Товарищество с ограниченной ответственностью «GeoFix»' => 'ТОО «GeoFix»',
        'GEOFIX LLP' => 'ТОО «GEOFIX»',
        'TOO Krones Kazakhstan' => 'ТОО «Krones Kazakhstan»',
        'TOO «Magnum Cash&Carry»' => 'ТОО «Magnum Cash&Carry»',
        'ТОО "ГК ПОРТ"' => 'ТОО «ГК ПОРТ»',
        'Акционерное общество "Казахтелеком"' => 'АО «Казахтелеком»',
        'TOOLS TRADE' => 'TOOLS TRADE',
    ] as $raw => $expected) same($expected, PartyText::normalize('party.name', 'party-declarant', $raw));
    // The consignor is a foreign person: its name stays as in the documents.
    same('GEOFIX LLP', PartyText::normalize('party.name', 'party-consignor', 'GEOFIX LLP'));
    same('150340020321', PartyText::normalize('party.taxId', 'party-declarant', 'БИН 150340020321'));
    same('150340020321', PartyText::normalize('party.taxId', 'party-declarant', 'BIN: 150340020321'));
});
