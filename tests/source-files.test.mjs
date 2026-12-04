import {test} from 'node:test';
import assert from 'node:assert/strict';
import {sourceFiles} from '../frontend/sourceFiles.ts';

test('variant tooltips list each source file once, in evidence order, and skip unknown evidence', () => {
  const evidence = {a: {documentName: '03011-КОНТРАКТ.pdf'}, b: {documentName: '04021-ИНВОЙС.pdf'}, c: {documentName: '03011-КОНТРАКТ.pdf'}, d: {}};
  assert.deepEqual(sourceFiles(['a', 'b', 'c', 'd', 'missing'], evidence), ['03011-КОНТРАКТ.pdf', '04021-ИНВОЙС.pdf']);
  assert.deepEqual(sourceFiles([], evidence), []);
});
