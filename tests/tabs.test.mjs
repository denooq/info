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
});

test('before recognition only documents can be opened',()=>{
  for(const phase of ['uploading','recognizing','documents']){
    const states=tabStates({phase,calculation:null,dataRevision:1},valid);
    assert.equal(states.documents,'wait');
    for(const tab of ['parties','transport','goods','costs','result'])assert.equal(states[tab],'locked',`${phase} ${tab}`);
  }
});

test('a missing graph 30 colours transport and locks the result',()=>{
  const states=tabStates({phase:'reviewing',calculation:null,dataRevision:3},invalid([{address:'declaration/_/deliveryPlace',code:'REQUIRED',message:'',graphId:'30',severity:'blocking'}]));
  assert.deepEqual(states,{documents:'ok',parties:'ok',transport:'wait',goods:'ok',costs:'ok',result:'locked'});
});

test('warnings do not colour a tab and a current calculation makes the result green',()=>{
  const warning={address:'graph/2/_',code:'REQUIRED',message:'',graphId:'2',severity:'warning'};
  const states=tabStates({phase:'calculated',calculation:{dataRevision:5},dataRevision:5},{valid:true,count:1,errors:[warning]});
  assert.equal(states.parties,'ok');assert.equal(states.result,'ok');
  assert.equal(tabStates({phase:'reviewing',calculation:{dataRevision:4},dataRevision:5},valid).result,'wait');
});
