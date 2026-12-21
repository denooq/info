<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\GraphDefaults;
use Customs\Domain\ReviewValidator;

/** Errors of a validation with the given code, as «address|rule». */
function headerErrors(array $state, string $code): array
{
    return array_values(array_map(fn(array $e): string => $e['address'] . '|' . ($e['rule'] ?? '-'), array_filter((new ReviewValidator())->validate($state)['errors'], fn(array $e): bool => $e['code'] === $code)));
}

test('EX-07-02, graph 7: no feature by default; a ticked feature needs a Kazakhstan code for procedure 40 (VAL-07-01); unticking clears the code', function (): void {
    $s = completeDraftState();
    $s['draft']['declaration']['referenceApplicable'] = null;
    unset($s['draft']['fieldStates']['declaration/_/referenceApplicable']);
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(false, $s['draft']['declaration']['referenceApplicable']);
    same([], headerErrors($s, 'FEATURE_REQUIRED'));
    $s['draft']['declaration']['referenceApplicable'] = true;
    $s['draft']['declaration']['referenceNumber'] = null;
    same(['declaration/_/referenceNumber|VAL-07-01'], headerErrors($s, 'FEATURE_REQUIRED'));
    $s['draft']['declaration']['referenceNumber'] = 'ПКТ';
    same(['declaration/_/referenceNumber|VAL-07-01'], headerErrors($s, 'FEATURE_INVALID'));
    $s['draft']['declaration']['referenceNumber'] = 'ПТД';
    same([], [...headerErrors($s, 'FEATURE_INVALID'), ...headerErrors($s, 'FEATURE_REQUIRED')]);
    $s['draft']['declaration']['referenceApplicable'] = false;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same(null, $s['draft']['declaration']['referenceNumber']);
});

test('EX-04-02, graph 4 (RULE-04-01, CALC-04-01, VAL-04-01): lists marked in graph 44 give «lists/sheets»; a plain packing list is not counted', function (): void {
    $s = completeDraftState();
    $s['draft']['documents'][] = ['id' => 'document-packing', ...(new Customs\Domain\Draft(new Customs\Domain\Registry()))->row('document'), 'kind' => '04131', 'number' => 'PL-1', 'date' => '2026-10-28', 'presentationCode' => '0', 'dateRequired' => true];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same([false, null, null], [$s['draft']['declaration']['specificationsApplicable'], $s['draft']['declaration']['specificationDocuments'], $s['draft']['declaration']['specificationSheets']]);
    // Two lists of 3 and 4 sheets → 2/7 (example of the prod card).
    $s['draft']['documents'][0]['listSheets'] = 3;
    $s['draft']['documents'][2]['listSheets'] = 4;
    $s['draft'] = GraphDefaults::apply($s['draft']);
    same([true, 2, 7], [$s['draft']['declaration']['specificationsApplicable'], $s['draft']['declaration']['specificationDocuments'], $s['draft']['declaration']['specificationSheets']]);
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Customs\Domain\Calculator())->calculate($s);
    same('2/7', (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$s['calculation'], 'consistent' => true]])['lists']);
    // A list without sheets is an error of graph 4.
    $s['draft']['documents'][2]['listSheets'] = 0;
    same(['document/document-packing/listSheets|VAL-04-01'], headerErrors($s, 'LIST_SHEETS'));
});

test('EX-01-02, graph 1: only the IM 40 declaration is supported (VAL-01-01); graph 44 checks carry the card IDs', function (): void {
    $s = completeDraftState();
    same([], headerErrors($s, 'PROCEDURE_UNSUPPORTED'));
    $s['draft']['declaration']['procedure'] = '80';
    same(['declaration/_/procedure|VAL-01-01'], headerErrors($s, 'PROCEDURE_UNSUPPORTED'));
    $s = completeDraftState();
    $s['draft']['documents'][0]['number'] = null;
    $s['draft']['documents'][0]['date'] = null;
    $id = $s['draft']['documents'][0]['id'];
    same(['document/' . $id . '/number|VAL-44-04'], headerErrors($s, 'DOCUMENT_NUMBER'));
    same(['document/' . $id . '/date|VAL-44-05'], headerErrors($s, 'DOCUMENT_DATE'));
    $s['draft']['documents'] = array_values(array_filter($s['draft']['documents'], fn(array $row): bool => $row['kind'] !== '03011'));
    truth(in_array('VAL-44-03', array_map(fn(string $e): string => explode('|', $e)[1], headerErrors($s, 'DOCUMENT_REQUIRED')), true));
    // A retail purchase: the receipt 04022 instead of the invoice, without a contract (VAL-44-03 softened).
    $s['draft']['documents'][0]['kind'] = '04022';
    same([], headerErrors($s, 'DOCUMENT_REQUIRED'));
    $s['draft']['documents'][0]['kind'] = '04023';
    truth(in_array('VAL-44-03', array_map(fn(string $e): string => explode('|', $e)[1], headerErrors($s, 'DOCUMENT_REQUIRED')), true));
});

test('examples of group 3 (EX-01-01, EX-07-01, EX-04-01, EX-44-02): printed graphs 1, 7, 4 and presentation 2/3 without a basis', function (): void {
    $s = completeDraftState();
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Customs\Domain\Calculator())->calculate($s);
    $print = (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$s['calculation'], 'consistent' => true]]);
    same(['ИМ', '40', 'ЭД'], $print['kind']);
    same('', $print['reference']);
    same('', $print['lists']);
    $s['draft']['documents'][0]['presentationCode'] = '2';
    same(['document/' . $s['draft']['documents'][0]['id'] . '/presentationCode|VAL-44-01'], headerErrors($s, 'DOCUMENT_PRESENTATION_BASIS'));
});
