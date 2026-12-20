<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\GraphDefaults;
use Customs\Domain\ReviewValidator;

function ruleCodes(array $state, string $code): array
{
    return array_values(array_filter((new ReviewValidator())->validate($state)['errors'], fn($e) => $e['code'] === $code));
}

test('graphs 17/17a stay Kazakhstan when a CMR names Uzbekistan and a warning asks to check it', function (): void {
    $s=completeDraftState();
    $s['draft']['declaration']['destinationCountry']='UZ';$s['draft']['fieldStates']['declaration/_/destinationCountry']=['status'=>'auto','candidateId'=>'c','evidenceIds'=>['e'],'conflict'=>false,'needsReview'=>false];
    $s['evidence']['e']=['documentName'=>'02015-CMR.pdf','quote'=>'Страна назначения: Узбекистан'];
    $s['candidates']['c']=['id'=>'c','address'=>'declaration/_/destinationCountry','value'=>'UZ','valid'=>true,'evidenceIds'=>['e']];
    same('KZ',GraphDefaults::apply($s['draft'])['declaration']['destinationCountry']);
    $warnings=ruleCodes($s,'DESTINATION_NOT_KZ');same(1,count($warnings));same('warning',$warnings[0]['severity']);
    truth(str_contains($warnings[0]['message'],'02015-CMR.pdf'),$warnings[0]['message']);
    $s['draft']['fieldStates']['declaration/_/destinationCountry']['status']='manual';
    same('UZ',GraphDefaults::apply($s['draft'])['declaration']['destinationCountry']);
});

function graph21(array $state): array
{
    foreach ((new Customs\Domain\CompactGraphs())->project($state) as $item) if ($item['graphId'] === '21' && $item['entityId'] === null) return $item;
    throw new RuntimeException('No graph 21');
}

function transportState(string $registration, string $mode, array $kinds = []): array
{
    $s=completeDraftState();unset($s['draft']['graphTexts']['graph/21/_']);
    foreach($s['draft']['transports'] as &$row){$row['mode']=$mode;$s['draft']['fieldStates']['transport/'.$row['id'].'/mode']=Customs\Domain\DeclarationDate::meta('manual');if($row['stage']==='arrival')$row['registration']=$registration;}unset($row);
    foreach($kinds as $kind)$s['draft']['documents'][]=['id'=>'doc-'.$kind,'kind'=>$kind,'goodsIds'=>[],'documentIds'=>[]];
    return $s;
}

test('graph 21 repeats graph 18 without the trailer until it is edited', function (): void {
    $item=graph21(transportState('944AKU11/994AQQ11','31'));
    same(['1:944AKU11, KZ','18'],[$item['value'],$item['mirrorOf']]);
    same('2:944AKU11;777ABC02, KZ',graph21(transportState('944AKU11/994AQQ11;777ABC02','31'))['value']);
});

test('graph 21 is empty for rail and post and holds only the vehicle count under transit', function (): void {
    $rail=graph21(transportState('12345678;87654321','20'));same([null,'not_applicable'],[$rail['value'],$rail['status']]);
    truth(array_filter((new ReviewValidator())->validate(transportState('12345678;87654321','20'))['errors'],fn($e)=>$e['graphId']==='21')===[],'Rail: graph 21 not required');
    // A transit declaration alone only asks the question (DT-Facts «transit»); after «Да» graph 21 is the number of vehicles, trailers not counted.
    $transit=transportState('944AKU11/994AQQ11','31',['09013']);
    same('1:944AKU11, KZ',graph21($transit)['value']);
    $transit['draft']['facts']['transit']=['value'=>'yes','source'=>'user','evidenceIds'=>[]];
    same('1',graph21($transit)['value']);
});

test('air transport: graph 18 has no registration country unless a document states it', function (): void {
    $s=transportState('KC908','40');$s['draft']['declaration']['dispatchCountry']='CN';
    foreach($s['draft']['transports'] as &$row){$row['country']=null;$row['transportType']=null;unset($s['draft']['fieldStates']['transport/'.$row['id'].'/country']);}unset($row);
    $draft=GraphDefaults::apply($s['draft']);
    same([null,null],array_column($draft['transports'],'country'));
    foreach((new Customs\Domain\CompactGraphs())->project($s) as $item)if(in_array($item['graphId'],['18','21'],true)&&$item['entityId']===null)same('1:KC908',$item['value']);
});

function modes(array $draft): array { $r=[];foreach($draft['transports'] as $row)$r[$row['stage']]=$row['mode'];return $r; }

test('graph 26 follows graph 25 until it is edited or a last-leg document gives another mode', function (): void {
    $draft=(new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty();
    foreach($draft['transports'] as &$row)if($row['stage']==='border'){$row['mode']='32';$draft['fieldStates']['transport/'.$row['id'].'/mode']=Customs\Domain\DeclarationDate::meta('auto');}unset($row);
    $arrival=null;foreach($draft['transports'] as $i=>$row)if($row['stage']==='arrival')$arrival=$i;
    $draft['transports'][$arrival]['mode']=null;unset($draft['fieldStates']['transport/'.$draft['transports'][$arrival]['id'].'/mode']);
    $draft=GraphDefaults::apply($draft);same(['arrival'=>'32','border'=>'32'],modes($draft));
    $id=$draft['transports'][$arrival]['id'];
    $draft['transports'][$arrival]['mode']='30';$draft['fieldStates']['transport/'.$id.'/mode']=Customs\Domain\DeclarationDate::meta('auto');
    same('30',modes(GraphDefaults::apply($draft))['arrival']);
    $draft['fieldStates']['transport/'.$id.'/mode']=Customs\Domain\DeclarationDate::meta('manual');$draft['transports'][$arrival]['mode']='40';
    same('40',modes(GraphDefaults::apply($draft))['arrival']);
});

function officeFill(string $point): array
{
    $filler=new Customs\FieldMapping\DraftFiller();
    $state=['draft'=>(new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty(),'candidates'=>[],'evidence'=>[],'documents'=>[]];
    $state['draft']['declaration']['borderOfficeName']=$point;
    return (new ReflectionMethod($filler,'borderOffice'))->invoke($filler,$state);
}

test('graph 29: a direct flight to Almaty maps to 55301 «Жетісу» (39855301); an ambiguous point asks the user', function (): void {
    $state=officeFill('ALA - Almaty');
    same(['55301','KZ'],[$state['draft']['declaration']['borderOfficeCode'],$state['draft']['declaration']['borderOfficeCountry']]);
    $label=array_values(array_filter(Customs\Domain\Registry::resource('catalogs')['lists']['customsOffices'],fn($o)=>$o['code']==='55301'))[0]['label'];
    truth(str_contains($label,'39855301'),$label);
    $state=officeFill('Шымкент');
    same(null,$state['draft']['declaration']['borderOfficeCode']);
    same(true,$state['draft']['fieldStates']['declaration/_/borderOfficeCode']['conflict']);
    truth(count(array_filter($state['candidates'],fn($c)=>$c['address']==='declaration/_/borderOfficeCode'))>1,'Variants to choose from');
    same('55301',(new Customs\Domain\Normalizer())->value(['type'=>'code','catalog'=>'customsOffices','id'=>'declaration.borderOfficeCode'],'39855301',null,''));
});

test('graph 30 from a 09026 temporary storage confirmation: kind 11, its office and certificate, not the office of graph 29', function (): void {
    $draft=(new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty();
    $draft['declaration']['borderOfficeCode']='55301';
    $draft['documents'][]=['id'=>'doc-09026','kind'=>'09026','goodsIds'=>[],'documentIds'=>[]];
    $draft['declaration']['locationRegistration']='KZ05VSY00003769';$draft['declaration']['locationOfficeCode']='55400';$draft['declaration']['locationCountry']='KZ';
    $draft=GraphDefaults::apply($draft);
    same(['11','55400','KZ05VSY00003769'],[$draft['declaration']['locationCode'],$draft['declaration']['locationOfficeCode'],$draft['declaration']['locationRegistration']]);
    $empty=GraphDefaults::apply((new Customs\Domain\Draft(new Customs\Domain\Registry()))->empty());
    $empty['declaration']['borderOfficeCode']='55301';$empty=GraphDefaults::apply($empty);
    same([null,null],[$empty['declaration']['locationCode'],$empty['declaration']['locationOfficeCode']]);
});

test('graphs 11 and 16 are not taken from graph 15, 34 or the bank; graph 16 without origins asks the user', function (): void {
    $s=completeDraftState();$s['draft']['declaration']['tradeCountry']=null;$s['draft']['declaration']['dispatchCountry']='DE';
    foreach($s['draft']['goods'] as &$g)$g['originCountry']=null;unset($g);
    $draft=GraphDefaults::apply($s['draft']);
    same([null,null],[$draft['declaration']['tradeCountry'],$draft['declaration']['originCountry']]);
    $projection=[];foreach((new Customs\Domain\CompactGraphs())->project($s) as $item)if($item['entityId']===null)$projection[$item['graphId']]=$item['value'];
    truth(!str_contains((string)($projection['11']??''),'DE')&&!str_contains((string)($projection['16']??''),'DE'),json_encode([$projection['11']??null,$projection['16']??null]));
    same(1,count(ruleCodes($s,'ORIGIN_REQUIRED')));
    $s['draft']['goods'][0]['originCountry']='CN';same([],ruleCodes($s,'ORIGIN_REQUIRED'));
});
