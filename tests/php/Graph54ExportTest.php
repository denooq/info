<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Graph54;
use Customs\Domain\GraphDefaults;

/** XML of a draft without the Keden header and graph 54, as a real session: the export path of /api/export/xml. */
function exportedXml(array $s, array $login): string
{
    $s['draft'] = Graph54::fromLogin(GraphDefaults::apply($s['draft']), $login);
    $s['confirmed'] = $s['artifactSet'] = null;
    $s['calculation'] = (new Customs\Domain\Calculator())->calculate($s);
    $snapshot = (new Customs\Export\Snapshot())->confirm($s, $s['calculation']['hash'])['confirmed'];
    return (new Customs\Export\XmlProfiles())->serialize($snapshot)['declaration.xml'];
}

function emptyHeader(array $s): array
{
    foreach (['officeCode', 'fillerType', 'filledBy', 'personId'] as $key) $s['draft']['keden'][$key] = null;
    foreach (['signatoryFirstName', 'signatoryLastName', 'signatoryMiddleName'] as $key) $s['draft']['declaration'][$key] = null;
    $s['draft']['declaration']['locationOfficeCode'] = '55301';
    $s['draft']['declaration']['representativeUsed'] = false;
    return $s;
}

test('graph 54 is filled automatically: the signatory and the Keden person from an EDS login, the header from the draft', function (): void {
    $xml = exportedXml(emptyHeader(completeDraftState()), ['method' => 'eds', 'iin' => '831201450952', 'fullName' => 'ИВАНОВ ИВАН ИВАНОВИЧ']);
    foreach (['<ccecd:CustomsOfficeCode>55301<', '<ccecd:FillerType>FILLER_DECLARANT<', '<ccecd:FilledBy>EMPLOYEE<', '<ccecd:PersonId>831201450952<', '>ИВАНОВ<', '>ИВАН<', '>ИВАНОВИЧ<'] as $part)
        truth(str_contains($xml, $part), $part);
});

test('a password login leaves graph 54 as it is: the XML has no person id; a representative fills as the customs representative', function (): void {
    $s = emptyHeader(completeDraftState());
    $s['draft']['declaration']['representativeUsed'] = true;
    $xml = exportedXml($s, ['method' => 'password', 'login' => 'admin']);
    truth(!str_contains($xml, 'PersonId'));
    truth(str_contains($xml, '<ccecd:FillerType>FILLER_CUSTOMS_REPRESENTATIVE<'));
});

