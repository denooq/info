<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

function freshDts(array $s): array { foreach(DTS_KEYS as $key){unset($s['draft']['declaration'][$key],$s['draft']['fieldStates']['declaration/_/'.$key]);} return $s; }

const DTS_KEYS=['dtsRelatedParties','dtsRelationInfluence','dtsCloseToTestValue','dtsBuyerRestrictions','dtsSaleConditions','dtsRoyalties','dtsResaleProceeds'];

test('the DTS questionnaire is in the registry and stays out of the AI mapping request', function(): void {
    $registry=new Customs\Domain\Registry();
    foreach(DTS_KEYS as $key){$field=$registry->field('declaration.'.$key);same('boolean',$field['type']);same([],$field['dtGraphs']);}
    $targets=array_column((new Customs\FieldMapping\FieldCatalog())->targets(),'field');
    foreach(DTS_KEYS as $key)truth(!in_array('declaration.'.$key,$targets,true),$key.' must not be a mapping target');
});

test('a new draft answers No and leaves 7b and 7c empty', function(): void {
    $s=freshDts(completeDraftState());$d=Customs\Domain\GraphDefaults::apply($s['draft'])['declaration'];
    foreach(Customs\Domain\GraphDefaults::DTS_DEFAULT_NO as $key)same(false,$d[$key]);
    same(null,$d['dtsRelationInfluence']);same(null,$d['dtsCloseToTestValue']);
    truth((new Customs\Domain\ReviewValidator())->validate($s)['valid']);
});

test('a legacy draft without answers gets the defaults', function(): void {
    $s=freshDts(completeDraftState());
    $d=Customs\Domain\GraphDefaults::apply($s['draft'])['declaration'];same(false,$d['dtsRoyalties']);
});

test('a manual answer survives and Yes in 7a requires 7b and 7c', function(): void {
    $s=freshDts(completeDraftState());$model=new Customs\Domain\Draft(new Customs\Domain\Registry());
    $s=$model->edit($s,'declaration.dtsRoyalties',null,true);
    same(true,Customs\Domain\GraphDefaults::apply($s['draft'])['declaration']['dtsRoyalties']);
    $s=$model->edit($s,'declaration.dtsRelatedParties',null,true);
    $r=(new Customs\Domain\ReviewValidator())->validate($s);truth(!$r['valid']);
    $messages=array_column(array_filter($r['errors'],fn($e)=>$e['graphId']==='DTS'),'message');
    truth(in_array('Ответьте на вопрос 7б опросника ДТС.',$messages,true));truth(in_array('Ответьте на вопрос 7в опросника ДТС.',$messages,true));
    errorCode('DECLARATION_INVALID',fn()=>(new Customs\Domain\ReviewValidator())->requireValid($s));
    $s=$model->edit($s,'declaration.dtsRelationInfluence',null,false);$s=$model->edit($s,'declaration.dtsCloseToTestValue',null,true);
    truth((new Customs\Domain\ReviewValidator())->validate($s)['valid']);
    $s=$model->edit($s,'declaration.dtsRelatedParties',null,false);
    same(null,Customs\Domain\GraphDefaults::apply($s['draft'])['declaration']['dtsCloseToTestValue']);
});
