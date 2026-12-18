import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {GOODS_GRAPHS,RESULT_GRAPHS,TAB_BLOCKS,TABS,tabOfGraph} from '../frontend/tabs.ts';

// The tab map of the MVP is compared with the prod table DT-Structure (copy in resources/registry):
// tab, block and UI type of every graph. Differences not yet closed by dt40-prod-conformance are listed in PENDING
// with the task that closes them; the list must be empty at the end of the change.
const json=path=>JSON.parse(readFileSync(new URL(`../${path}`,import.meta.url),'utf8'));
const prod=json('resources/registry/dt-structure.prod.v1.json');
const editors=new Map(json('resources/registry/graph-editors.im40.v3.json').graphs.map(graph=>[graph.graphId,graph]));
const fields=new Map(json('resources/registry/fields.v1.json').fields.map(field=>[field.id,field]));

const HIDDEN='Не показываются';
const tabLabel=id=>TABS.find(tab=>tab.id===id)?.label??id;

/** UI type of a graph as the MVP renders it, from its editor kind and the type of its single input. */
function uiOf(graphId,placement) {
  const editor=editors.get(graphId);
  if(!editor)return null;
  if(placement.tab===HIDDEN)return 'UI-10';
  switch(editor.editorKind) {
    case 'text':return 'UI-01';
    case 'popup-fields':case 'blocks':return 'UI-03';
    case 'currency':case 'rate':case 'signature':return 'UI-04';
    case 'documents':return 'UI-07';
    case 'readonly':return placement.tab===tabLabel('result')?'UI-09':'UI-08';
    case 'fields':{
      const field=fields.get(editor.visibleInputs[0]);
      if(field?.id==='goods.commodityCode')return 'UI-11';
      return field?.type==='code'?'UI-02':'UI-01';
    }
    default:return 'UI-10';
  }
}

/** Where the MVP shows a graph: data-tab blocks, goods blocks, the documents step, the calculation tab or nowhere. */
function placementOf(graphId) {
  for(const [tab,blocks] of Object.entries(TAB_BLOCKS))for(const block of blocks)if(block.graphs.includes(graphId))return {tab:tabLabel(tab),block:block.title};
  if(GOODS_GRAPHS.includes(graphId))return {tab:tabLabel('goods'),block:'Товар N'};
  if(RESULT_GRAPHS.includes(graphId))return {tab:tabLabel('result'),block:'—'};
  if(editors.get(graphId)?.editorKind==='documents')return {tab:tabLabel('documents'),block:'—'};
  return {tab:HIDDEN,block:'—'};
}

/** Sections that are not graphs: the MVP place of each prod row keyed by its link text. */
const SECTIONS={
  'Словарь фактов':{tab:tabLabel('questions'),block:'По декларации; по товару N; таможенная стоимость',ui:'UI-12'},
  'Расходы и вычеты':{tab:tabLabel('costs'),block:'Таможенная стоимость',ui:'UI-07'},
  'Декларация таможенной стоимости':{tab:tabLabel('costs'),block:'Таможенная стоимость',ui:'UI-07'},
};

/** Known differences, each closed by a task of dt40-prod-conformance (tasks.md). */
const PENDING={
  '1':{diff:'вкладка «Не показываются» ≠ «Шапка страницы»; UI-10 ≠ UI-02',task:'3.2'},
  '7':{diff:'вкладка «Не показываются» ≠ «Шапка страницы»; UI-10 ≠ UI-05',task:'3.2'},
  '4':{diff:'вкладка «Не показываются» ≠ «Документы»; UI-10 ≠ UI-08',task:'3.3'},
  '17':{diff:'UI-08 ≠ UI-02',task:'5.2'},
  '18':{diff:'UI-01 ≠ UI-06',task:'5.3'},
  '26':{diff:'UI-02 ≠ UI-06',task:'5.3'},
  '21':{diff:'UI-01 ≠ UI-06',task:'5.4'},
  '25':{diff:'UI-02 ≠ UI-06',task:'5.4'},
  '19':{diff:'UI-03 ≠ UI-05',task:'5.5'},
  '29':{diff:'UI-01 ≠ UI-02',task:'5.6'},
  '30':{diff:'UI-03 ≠ UI-04',task:'5.7'},
  '41':{diff:'UI-03 ≠ UI-11',task:'6.4'},
  '35':{diff:'UI-01 ≠ UI-04',task:'6.6'},
  '38':{diff:'UI-01 ≠ UI-04',task:'6.6'},
  '39':{diff:'UI-01 ≠ UI-05',task:'6.8'},
  '40':{diff:'вкладка «Не показываются» ≠ «Товары»; UI-10 ≠ UI-06',task:'6.9'},
  '48':{diff:'вкладка «Не показываются» ≠ «Стоимость и платежи»; UI-10 ≠ UI-07',task:'7.6'},
};

function differences() {
  const found={};
  for(const row of prod.rows) {
    const expectedTab=row.tab.startsWith(HIDDEN)?HIDDEN:row.tab;
    const expectedBlock=row.tab.startsWith(HIDDEN)?'—':row.block;
    const items=row.graphs?row.graphs.filter(id=>editors.has(id)||id==='B').map(id=>{
      const placement=id==='B'?{tab:tabLabel('costs'),block:'Уплата'}:placementOf(id);
      return [id,{...placement,ui:id==='B'?'UI-07':uiOf(id,placement)}];
    }):[[row.key,SECTIONS[row.key]??{tab:'нет',block:'—',ui:'нет'}]];
    for(const [id,actual] of items) {
      const diff=[];
      if(actual.tab!==expectedTab)diff.push(`вкладка «${actual.tab}» ≠ «${expectedTab}»`);
      else if(actual.block!==expectedBlock)diff.push(`блок «${actual.block}» ≠ «${expectedBlock}»`);
      if(actual.ui!==row.ui)diff.push(`${actual.ui} ≠ ${row.ui}`);
      if(diff.length)found[id]=diff.join('; ');
    }
  }
  return found;
}

test('the tab map of the MVP matches the prod DT-Structure, apart from the listed pending differences',()=>{
  const found=differences();
  const unexpected=Object.fromEntries(Object.entries(found).filter(([id,text])=>PENDING[id]?.diff!==text));
  const closed=Object.keys(PENDING).filter(id=>!(id in found));
  assert.deepEqual(unexpected,{},'new differences from the prod tab map (or a changed text of a pending one)');
  assert.deepEqual(closed,[],'pending differences already closed: remove them from PENDING');
});

test('errors of a graph open the tab where the graph is shown',()=>{
  for(const [tab,blocks] of Object.entries(TAB_BLOCKS))for(const block of blocks)for(const id of block.graphs)assert.equal(tabOfGraph(id),tab,`graph ${id}`);
  for(const id of GOODS_GRAPHS)assert.equal(tabOfGraph(id),'goods',`graph ${id}`);
});
