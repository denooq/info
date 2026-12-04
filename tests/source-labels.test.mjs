import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {documentLabel,sourceLabels,sourceFiles} from '../frontend/sourceLabels.ts';

const kindLabels=JSON.parse(readFileSync('resources/registry/catalogs.v1.json','utf8')).lists.documentKinds;
const context={
  kindLabels,
  documents:[{id:'cmr',name:'02016-СМР.pdf',documentKind:'02016'},{id:'inv',name:'04021-ИНВОЙС.pdf',documentKind:'04021'},{id:'pl',name:'04131-УПАКОВОЧНЫЙ.pdf',documentKind:'04131'},{id:'other',name:'Письмо.pdf',documentKind:'99999'}],
  evidence:{a:{documentId:'inv',documentName:'04021-ИНВОЙС.pdf'},b:{documentId:'cmr',documentName:'02016-СМР.pdf'},c:{documentId:'pl',documentName:'04131-УПАКОВОЧНЫЙ.pdf'},d:{documentId:'inv',documentName:'04021-ИНВОЙС.pdf'},e:{documentId:'other',documentName:'Письмо.pdf'}},
};

test('variant buttons are labelled by the short document kind, each once',()=>{
  assert.equal(sourceLabels(['a','b','c','d'],context),'Инвойс, Транспортная накладная, Упаковочный лист');
  assert.equal(documentLabel(context.evidence.e,context),'Письмо');
  assert.equal(documentLabel({documentId:null,documentName:'Скан.PDF'},context),'Скан');
});

test('source tooltips list unique file names only',()=>{
  assert.deepEqual(sourceFiles(['a','b','d','missing'],context),['04021-ИНВОЙС.pdf','02016-СМР.pdf']);
});
