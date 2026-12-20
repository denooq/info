<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Draft;
use Customs\Domain\GraphDefaults;
use Customs\Domain\GraphEdits;
use Customs\Domain\Registry;

// Closing of group 5 (task 5.10): the print-control examples of the prod cards (KZ01) and their negative examples.
function transportExample(): array
{
    $s = completeDraftState(2);
    $edit = fn(array $state, string $field, mixed $value): array => (new Draft(new Registry()))->edit($state, $field, null, $value);
    $s = $edit($s, 'declaration.dispatchCountry', 'CN');
    $s = $edit($s, 'declaration.destinationCountry', 'KZ');
    foreach ($s['draft']['goods'] as $i => $goods) { $s['draft']['goods'][$i]['originCountry'] = 'CN'; $s['draft']['goods'][$i]['packageQuantity'] = $i === 0 ? 100 : 36; }
    $s['draft']['declaration']['packageCount'] = 136;
    foreach ($s['draft']['transports'] as $i => $row) { $s['draft']['transports'][$i]['mode'] = '31'; $s['draft']['transports'][$i]['country'] = 'KZ'; }
    $s = (new GraphEdits())->edit($s, '18', null, '111AAA01/22AAA01');
    unset($s['draft']['graphTexts']['graph/21/_']);
    $s = (new GraphEdits())->edit($s, '29', null, '57503; KZ; Т/П «ДОСТЫК»');
    foreach (['locationCode' => '11', 'locationOfficeCode' => '55400', 'locationRegistration' => 'KZ05VSY00003769'] as $key => $value) $s = $edit($s, 'declaration.'.$key, $value);
    $s['draft']['facts']['container'] = ['value' => 'no', 'source' => 'user', 'evidenceIds' => []];
    $s['draft']['containers'] = []; $s['draft']['declaration']['containerNumbers'] = [];
    $s['draft'] = GraphDefaults::apply($s['draft']);
    return $s;
}

test('EX-06-01, EX-15-01, EX-16-01, EX-17-01, EX-18-01, EX-19-01, EX-21-01, EX-29-01, EX-30-01: graphs of «Перевозка» as printed', function (): void {
    $s = transportExample();
    $s['confirmed'] = $s['artifactSet'] = null;
    $calculation = (new Customs\Domain\Calculator())->calculate($s);
    $m = (new Customs\Export\DeclarationPrint())->model([...$s, 'calculation' => [...$calculation, 'consistent' => true]]);
    same('136', $m['packageCount']);
    same(['КИТАЙ', 'CN'], [$m['dispatchCountry'], $m['dispatchCode']]);
    same('КИТАЙ', $m['originCountry']);
    same(['КАЗАХСТАН', 'KZ'], [$m['destinationCountry'], $m['destinationCode']]);
    same(['2:111AAA01/22AAA01 KZ', '31'], [$m['arrival'], $m['inlandMode']]);
    same(['2:111AAA01/22AAA01', 'KZ', '31'], $m['arrivalParts']);
    same('0', $m['container']);
    same(['1:111AAA01 KZ', '31'], [$m['border'], $m['borderMode']]);
    same('39857503', $m['borderOffice']);
    same('11, 55400, KZ05VSY00003769', $m['location']);
});

test('EX-06-02, EX-18-02, EX-19-02, EX-21-02, EX-30-02: the negative examples give their checks', function (): void {
    $rules = fn(array $state): array => array_values(array_unique(array_filter(array_map(fn(array $e): ?string => $e['rule'] ?? null, (new Customs\Domain\ReviewValidator())->validate($state)['errors']))));
    $s = transportExample();
    $base = $rules($s);
    foreach (['VAL-06-01', 'VAL-18-01', 'VAL-19-01', 'VAL-21-01', 'VAL-30-01'] as $rule) truth(!in_array($rule, $base, true), $rule.' in the clean example');
    $s6 = $s; $s6['draft']['goods'][1]['packageQuantity'] = 30;
    truth(in_array('VAL-06-01', $rules($s6), true), 'EX-06-02');
    $s18 = $s; $s18['draft']['graphTexts']['graph/18/_']['value'] = '3:111AAA01/22AAA01, KZ'; $s18['draft']['graphTexts']['graph/18/_']['error'] = 'x';
    truth(in_array('VAL-18-01', $rules($s18), true), 'EX-18-02');
    $s19 = $s; $s19['draft']['containers'] = [['id' => 'container-1', 'number' => 'MSKU1234565', 'lengthCode' => '4', 'sizeCode' => '5', 'typeCode' => 'G1']];
    truth(in_array('VAL-19-01', $rules($s19), true), 'EX-19-02');
    $s21 = $s; $s21['draft']['facts']['transit'] = ['value' => 'yes', 'source' => 'user', 'evidenceIds' => []];
    $s21['draft']['graphTexts']['graph/21/_'] = ['value' => '1:111AAA01, KZ', 'status' => 'manual', 'evidenceIds' => [], 'error' => null];
    truth(in_array('VAL-21-01', $rules($s21), true), 'EX-21-02');
    $s30 = $s; $s30['draft']['declaration']['locationRegistration'] = null;
    truth(in_array('VAL-30-01', $rules($s30), true), 'EX-30-02');
});
