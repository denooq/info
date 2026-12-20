import {test} from 'node:test';
import assert from 'node:assert/strict';
import {tabOfError,tabStates} from '../frontend/tabs.ts';

const valid={valid:true,count:0,errors:[]};
const invalid=errors=>({valid:false,count:errors.length,errors});

test('errors map to the tab that shows their graph or address',()=>{
  assert.equal(tabOfError({address:'declaration/_/deliveryPlace',graphId:'30'}),'transport');
  assert.equal(tabOfError({address:'graph/8/_',graphId:'8'}),'parties');
  assert.equal(tabOfError({address:'goods/goods-1/tariffConfirmed'}),'goods');
  assert.equal(tabOfError({address:'cost/cost-1/direction'}),'costs');
  assert.equal(tabOfError({address:'document/doc-1/number'}),'documents');
  assert.equal(tabOfError({address:'graph/23/_',graphId:'23'}),'costs');
  assert.equal(tabOfError({address:'fact/container',graphId:'FACTS'}),'questions');
  assert.equal(tabOfError({address:'goods/goods-1/hasQuota',graphId:'39'}),'goods');
  assert.equal(tabOfError({address:'declaration/_/dtsRelationInfluence',graphId:'DTS'}),'questions');
});

test('an empty graph colours its tab without a validation error; a source conflict does not',()=>{
  const editors=[{graphId:'29',status:'missing'},{graphId:'33',status:'conflict'},{graphId:'2',status:'auto'},{graphId:'19',status:'auto'}];
  const states=tabStates({phase:'reviewing',calculation:null,dataRevision:3,graphProjection:{editors}},valid);
  assert.equal(states.transport,'wait');assert.equal(states.goods,'ok');assert.equal(states.parties,'ok');assert.equal(states.result,'wait');
});

test('before recognition only documents can be opened',()=>{
  for(const phase of ['uploading','recognizing','documents']){
    const states=tabStates({phase,calculation:null,dataRevision:1},valid);
    assert.equal(states.documents,'wait');
    for(const tab of ['questions','parties','transport','goods','costs','result'])assert.equal(states[tab],'locked',`${phase} ${tab}`);
  }
});

test('a missing graph 30 colours transport and locks the result',()=>{
  const states=tabStates({phase:'reviewing',calculation:null,dataRevision:3},invalid([{address:'declaration/_/deliveryPlace',code:'REQUIRED',message:'',graphId:'30',severity:'blocking'}]));
  assert.deepEqual(states,{documents:'ok',questions:'ok',parties:'ok',transport:'wait',goods:'ok',costs:'ok',result:'locked'});
});

test('a warning stays on its field and does not colour the tab; a current calculation makes the result green',()=>{
  const warning={address:'graph/2/_',code:'REQUIRED',message:'',graphId:'2',severity:'warning'};
  const states=tabStates({phase:'calculated',calculation:{dataRevision:5},dataRevision:5},{valid:true,count:1,errors:[warning]});
  assert.equal(states.parties,'ok');assert.equal(states.result,'ok');
  assert.equal(tabStates({phase:'calculated',calculation:{dataRevision:5},dataRevision:5},valid).parties,'ok');
  assert.equal(tabStates({phase:'reviewing',calculation:{dataRevision:4},dataRevision:5},valid).result,'wait');
});

test('«Опросник» opens after the documents; the graph tabs open together once the server unlocks them',()=>{
  const locked=tabStates({phase:'reviewing',calculation:null,dataRevision:2,access:{questions:'wait',graphs:'locked',reason:'Ответьте на вопросы на вкладке «Опросник»'}},valid);
  assert.deepEqual([locked.questions,locked.parties,locked.transport,locked.goods,locked.costs,locked.result],['wait','locked','locked','locked','locked','locked']);
  // A question that appears later: «Опросник» waits, the graph tabs stay open.
  const later=tabStates({phase:'reviewing',calculation:null,dataRevision:2,access:{questions:'wait',graphs:'open',reason:null}},valid);
  assert.deepEqual([later.questions,later.parties,later.costs],['wait','ok','ok']);
});
