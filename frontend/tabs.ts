import type {Session} from './types';

export type Tab='documents'|'parties'|'transport'|'goods'|'costs'|'result';
export type TabState='ok'|'wait'|'locked';
type Validation=Session['validation'];
type ValidationError=Validation['errors'][number];

export const TABS:{id:Tab;label:string}[]=[
  {id:'documents',label:'Документы'},
  {id:'parties',label:'Участники'},
  {id:'transport',label:'Перевозка'},
  {id:'goods',label:'Товары'},
  {id:'costs',label:'Стоимость и платежи'},
  {id:'result',label:'Расчёт и печать'},
];

/** Agreed layout: which tab holds each graph. Graphs not listed here belong to "costs". */
const GRAPH_TABS:Record<string,Tab>={
  '1':'parties','2':'parties','4':'parties','7':'parties','8':'parties','9':'parties','14':'parties',
  '6':'transport','15':'transport','15a':'transport','16':'transport','17':'transport','17a':'transport','18':'transport','19':'transport','21':'transport','25':'transport','26':'transport','29':'transport','30':'transport',
  '3':'goods','5':'goods','31':'goods','32':'goods','33':'goods','34':'goods','35':'goods','36':'goods','37':'goods','38':'goods','39':'goods','40':'goods','41':'goods','42':'goods','43':'goods','45':'goods','46':'goods','47':'goods',
  '44':'documents',
};
const SCOPE_TABS:Record<string,Tab>={party:'parties',transport:'transport',package:'transport',goods:'goods',document:'documents',cost:'costs',rate:'costs',rates:'costs',payment:'costs',declaration:'costs'};

export const REVIEWED_PHASES=['reviewing','calculation','calculated'];

export function tabOfGraph(graphId:string):Tab { return GRAPH_TABS[graphId]??'costs'; }

/** Tab that shows the field of a validation error: by graph when known, otherwise by the address scope. */
export function tabOfError(error:Pick<ValidationError,'address'|'graphId'>):Tab {
  if(error.graphId)return tabOfGraph(error.graphId);
  const [scope,id]=error.address.split('/');
  if(scope==='graph'&&id)return tabOfGraph(id);
  return SCOPE_TABS[scope]??'costs';
}

/** State of every tab: before recognition only documents are open; the result tab needs a valid declaration. Warnings do not colour a tab. */
export function tabStates(session:Pick<Session,'phase'|'calculation'|'dataRevision'>,validation:Validation):Record<Tab,TabState> {
  const reviewed=REVIEWED_PHASES.includes(session.phase);
  const failing=new Set(validation.errors.filter(e=>e.severity!=='warning').map(tabOfError));
  const state=(tab:Tab):TabState=>!reviewed?'locked':failing.has(tab)?'wait':'ok';
  const current=!!session.calculation&&(session.calculation as {dataRevision?:number}).dataRevision===session.dataRevision;
  return {
    documents:!reviewed?'wait':failing.has('documents')?'wait':'ok',
    parties:state('parties'),transport:state('transport'),goods:state('goods'),costs:state('costs'),
    result:!reviewed||!validation.valid||failing.size>0?'locked':current&&session.phase==='calculated'?'ok':'wait',
  };
}
