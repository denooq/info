import {test} from 'node:test';
import assert from 'node:assert/strict';
import {documentKindLabels, sourceFiles} from '../frontend/sourceFiles.ts';

test('variant tooltips list each source file once, in evidence order, and skip unknown evidence', () => {
  const evidence = {a: {documentName: '03011-КОНТРАКТ.pdf'}, b: {documentName: '04021-ИНВОЙС.pdf'}, c: {documentName: '03011-КОНТРАКТ.pdf'}, d: {}};
  assert.deepEqual(sourceFiles(['a', 'b', 'c', 'd', 'missing'], evidence), ['03011-КОНТРАКТ.pdf', '04021-ИНВОЙС.pdf']);
  assert.deepEqual(sourceFiles([], evidence), []);
});

test('source rows name the document kind next to the file so the priority order is readable', () => {
  const kindOf = documentKindLabels([{id: 'd1', documentKind: '04021'}, {id: 'd2', documentKind: null}, {id: 'd3', documentKind: '09999'}], [{code: '04021', label: 'Счет-фактура (инвойс)'}]);
  const evidence = {a: {documentId: 'd1', documentName: 'инвойс.pdf'}, b: {documentId: 'd2', documentName: 'скан.pdf'}, c: {documentId: 'd3', documentName: 'прочее.pdf'}};
  assert.deepEqual(sourceFiles(['a', 'b', 'c'], evidence, kindOf), ['инвойс.pdf · 04021 Счет-фактура (инвойс)', 'скан.pdf', 'прочее.pdf · 09999']);
});
