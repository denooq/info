import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const read=name=>JSON.parse(readFileSync(`resources/registry/${name}`,'utf8'));
const manifest=read('graph-editors.im40.v3.json');
const source=read('graphs.im40.v2.json');
test('explicit editors cover all 54 graphs and 57 source positions',()=>{
  assert.equal(manifest.graphs.length,54);
  assert.equal(new Set(manifest.graphs.map(g=>g.graphId)).size,54);
  const positions=manifest.graphs.flatMap(g=>[g.graphId,...g.childPositions]);
  assert.deepEqual(positions.sort(),source.graphs.map(g=>g.id).sort());
  // Graphs 4 (calculated from graph 44) and 7 (declaration feature, UI-05) are active since dt40-prod-conformance 3.2–3.3.
  assert.equal(manifest.graphs.filter(g=>g.editorKind==='inactive').length,12);
  for(const id of ['2','8','9','14']){
    const g=manifest.graphs.find(g=>g.graphId===id);
    assert.equal(g.editorKind,'text');assert.deepEqual(g.visibleInputs,[]);
  }
  for(const id of ['12','45','46','47']){
    const g=manifest.graphs.find(g=>g.graphId===id);
    assert.equal(g.readOnlyWhen,true);assert.deepEqual(g.visibleInputs,[]);
  }
});
test('money mass date and quantities have declared typed controls',()=>{
  const field=id=>manifest.graphs.find(g=>g.graphId===id).visibleInputs;
  assert.deepEqual(field('42'),['goods.invoiceValue']);
  assert.deepEqual(field('35'),['goods.grossMass']);
  assert.deepEqual(field('38'),['goods.netMass']);
  const popup=id=>manifest.graphs.find(g=>g.graphId===id).popupFields??[];
  assert.ok([...field('41'),...popup('41')].includes('goods.additionalQuantity'));
  assert.ok(!manifest.graphs.flatMap(g=>g.visibleInputs).some(id=>/secondaryAdditional|quotaUnit|quotaQuantity/.test(id)));
  assert.ok(field('54').includes('declaration.signatureDate'));
  assert.ok(!manifest.graphs.flatMap(g=>g.visibleInputs).some(id=>/vatRate|feeBase|feeAdditional/.test(id)));
});
