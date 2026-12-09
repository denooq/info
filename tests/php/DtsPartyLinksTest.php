<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\GraphDefaults;

function dtsPartyClear(array $s): array
{
    foreach($s['draft']['parties'] as &$party)if(in_array($party['role'],['seller','buyer'],true))foreach(['name','country','city','street','taxId','sameAsRole'] as $key)$party[$key]=null;
    unset($party);return $s;
}
function dtsPartyRole(array $draft,string $role): array { foreach($draft['parties'] as $party)if($party['role']===$role)return $party; throw new RuntimeException($role); }

test('seller and buyer always link to the consignor and the consignee', function(): void {
    $s=dtsPartyClear(completeDraftState());
    $draft=GraphDefaults::apply($s['draft']);
    same('consignor',dtsPartyRole($draft,'seller')['sameAsRole']);same('consignee',dtsPartyRole($draft,'buyer')['sameAsRole']);
    same('rule',$draft['fieldStates']['party/party-seller/sameAsRole']['status']);
    $legacy=completeDraftState();
    foreach($legacy['draft']['parties'] as &$party)if($party['role']==='seller'){$party['name']='Вручную введённый продавец';$party['city']=null;$party['sameAsRole']=null;}
    unset($party);
    same('consignor',dtsPartyRole(GraphDefaults::apply($legacy['draft']),'seller')['sameAsRole']);
});

test('calculation does not require seller and buyer details', function(): void {
    $s=dtsPartyClear(completeDraftState());
    $result=(new Customs\Domain\Validator(new Customs\Domain\Registry()))->validate(['draft'=>GraphDefaults::apply($s['draft'])]+$s);
    same([],array_values(array_filter($result['errors'],fn($e)=>preg_match('#^party/party-(seller|buyer)/#',$e['address']))));
    $calc=(new Customs\Domain\Calculator())->calculate($s);truth($calc['consistent']);
});

test('DTS export resolves the seller and buyer through the links', function(): void {
    $s=dtsPartyClear(completeDraftState());$draft=GraphDefaults::apply($s['draft']);
    $party=new ReflectionMethod(Customs\Export\XmlProfiles::class,'party');
    $xml=new Customs\Export\XmlProfiles();
    same(dtsPartyRole($draft,'consignor')['name'],$party->invoke($xml,$draft,'seller')['name']);
    same(dtsPartyRole($draft,'consignee')['name'],$party->invoke($xml,$draft,'buyer')['name']);
});
