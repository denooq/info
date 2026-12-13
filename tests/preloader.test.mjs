import {test} from 'node:test';
import assert from 'node:assert/strict';
import {formatElapsed,recognitionDetails,retryNote,MAPPING_STAGE} from '../frontend/recognition.ts';

test('preloader time is whole seconds, minutes from one minute',()=>{
  assert.equal(formatElapsed(0),'0 с');assert.equal(formatElapsed(47999),'47 с');assert.equal(formatElapsed(107000),'1 мин 47 с');assert.equal(formatElapsed(-5),'0 с');
});

test('preloader shows the file counter, then the AI stage once every file is read',()=>{
  const s={phase:'recognizing',documents:[{id:'a',status:'recognized'},{id:'b',status:'recognizing'}],jobs:[{kind:'ocr',documentId:'b',status:'running'}]};
  assert.equal(recognitionDetails(s),'Распознано файлов: 1 из 2');
  s.documents[1].status='recognized';s.jobs=[{kind:'mapping',status:'running'}];
  assert.equal(recognitionDetails(s),MAPPING_STAGE);
  assert.equal(recognitionDetails({...s,documents:[{id:'a',status:'recognized'},{id:'b',status:'error'}]}),`${MAPPING_STAGE} · ошибок распознавания: 1`);
  assert.equal(recognitionDetails({...s,documents:[]}),undefined);
});

test('a retried AI job shows the attempt number and the wait',()=>{
  const now=1_000_000_000;const error={code:'MAPPING_UNAVAILABLE',message:'x'};
  assert.equal(retryNote({jobs:[{kind:'mapping',status:'running',attempts:1,error:null}]},now),undefined);
  assert.equal(retryNote({jobs:[{kind:'mapping',status:'queued',attempts:1,nextAttemptAt:now/1000+15,error}]},now),'ИИ не ответил, повторяем запрос (попытка 2) через 15 с');
  assert.equal(retryNote({jobs:[{kind:'mapping',status:'running',attempts:2,error}]},now),'ИИ не ответил, повторяем запрос (попытка 2)');
});
