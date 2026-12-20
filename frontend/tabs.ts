import type {Session} from './types';

export type Tab='documents'|'questions'|'parties'|'transport'|'goods'|'costs'|'result';
export type TabState='ok'|'wait'|'locked';
type Validation=Session['validation'];
type ValidationError=Validation['errors'][number];

export const TABS:{id:Tab;label:string}[]=[
  {id:'documents',label:'Документы'},
  {id:'questions',label:'Вопросы'},
  {id:'parties',label:'Участники'},
  {id:'transport',label:'Перевозка'},
  {id:'goods',label:'Товары'},
  {id:'costs',label:'Стоимость и платежи'},
  {id:'result',label:'Расчёт и печать'},
];

/** Agreed layout: which tab holds each graph. Graphs not listed here belong to "costs". */
const GRAPH_TABS:Record<string,Tab>={
  // Graphs 1 and 7 are in the page header above the tabs; their errors colour «Документы», the first tab. Graph 4 is under the documents table.
  // Graph 1 is chosen when the declaration is created; graph 7 is a question on «Вопросы» (prod DT-07 §8).
  '1':'documents','7':'questions','4':'documents',
  '2':'parties','8':'parties','9':'parties','14':'parties',
  '6':'transport','15':'transport','15a':'transport','16':'transport','17':'transport','17a':'transport','18':'transport','19':'transport','21':'transport','25':'transport','26':'transport','29':'transport','30':'transport',
  '3':'goods','5':'goods','31':'goods','32':'goods','33':'goods','34':'goods','35':'goods','36':'goods','37':'goods','38':'goods','39':'goods','40':'goods','41':'goods','42':'goods','43':'goods','45':'goods','46':'goods','47':'goods',
  '44':'documents',
  // Questions about facts and the DTS questionnaire 7a–9b are on «Вопросы».
  'FACTS':'questions','DTS':'questions',
};
const SCOPE_TABS:Record<string,Tab>={fact:'questions',party:'parties',transport:'transport',package:'transport',goods:'goods',document:'documents',cost:'costs',rate:'costs',rates:'costs',payment:'costs',declaration:'costs'};

/** Graphs of the documents tab besides graph 44. */
export const DOCUMENT_GRAPHS=['4'];

export const REVIEWED_PHASES=['reviewing','calculation','calculated'];

export function tabOfGraph(graphId:string):Tab { return GRAPH_TABS[graphId]??'costs'; }

/** Tab that shows the field of a validation error: by graph when known, otherwise by the address scope. */
export function tabOfError(error:Pick<ValidationError,'address'|'graphId'>):Tab {
  if(error.graphId)return tabOfGraph(error.graphId);
  const [scope,id]=error.address.split('/');
  if(scope==='graph'&&id)return tabOfGraph(id);
  return SCOPE_TABS[scope]??'costs';
}

/**
 * State of every tab: before recognition only documents are open. A data tab waits (orange) while one of its graphs
 * is empty or has a conflict, or while it has an error or a warning; the result tab needs a valid declaration and
 * follows only the blocking errors.
 */
export function tabStates(session:Pick<Session,'phase'|'calculation'|'dataRevision'>&Partial<Pick<Session,'graphProjection'|'access'>>,validation:Validation):Record<Tab,TabState> {
  const reviewed=REVIEWED_PHASES.includes(session.phase);
  const blocking=new Set(validation.errors.filter(e=>e.severity!=='warning').map(tabOfError));
  const failing=new Set([...blocking,...validation.errors.map(tabOfError)]);
  for(const item of session.graphProjection?.editors??[])if(['missing','conflict'].includes(item.status))failing.add(tabOfGraph(item.graphId));
  // Access from the server: «Вопросы» opens after the documents, the graph tabs open together once the questions are answered.
  const graphsOpen=reviewed&&(session.access?.graphs??'open')==='open';
  const state=(tab:Tab):TabState=>!graphsOpen?'locked':failing.has(tab)?'wait':'ok';
  const current=!!session.calculation&&(session.calculation as {dataRevision?:number}).dataRevision===session.dataRevision;
  return {
    documents:!reviewed?'wait':failing.has('documents')?'wait':'ok',
    questions:!reviewed?'locked':session.access?.questions==='wait'||failing.has('questions')?'wait':'ok',
    parties:state('parties'),transport:state('transport'),goods:state('goods'),costs:state('costs'),
    result:!graphsOpen||!validation.valid||blocking.size>0?'locked':current&&session.phase==='calculated'?'ok':'wait',
  };
}

export type GraphBlock={title:string;graphs:string[]};
/** Agreed blocks of the data tabs. Goods graphs repeat per goods item; results (12, 45–47, B) and graph 44 are not on input tabs. */
export const TAB_BLOCKS:Record<'parties'|'transport'|'costs',GraphBlock[]>={
  parties:[{title:'Отправитель и получатель',graphs:['2','8']},{title:'Лица по декларации',graphs:['9','14']}],
  transport:[{title:'Страны',graphs:['15','16','17']},{title:'Транспорт',graphs:['18','21','25','26','19']},{title:'Место и грузовые места',graphs:['29','30','6']}],
  costs:[{title:'Сделка',graphs:['22','23','20','24','11']}],
};
/** Graphs shown only as calculation results on «Расчёт и печать». */
export const RESULT_GRAPHS=['12','45','46','47'];
export const GOODS_GRAPHS=['31','33','34','35','36','37','38','39','40','41','42','43'];
/** Graph pairs shown as one row: the number in the row label. */
export const GRAPH_PAIRS:Record<string,string>={'15':'15/15а','17':'17/17а','18':'18/26','21':'21/25','22':'22/23','35':'35/38'};
/** Graphs shown inside the row of another graph (DT-18, DT-21 §8): 26 in 18, 25 in 21. */
export const PAIRED_GRAPHS:Record<string,string>={'26':'18','25':'21','38':'35','23':'22'};
/** Row titles of graph pairs (DT-Structure, «Перевозка»). */
export const GRAPH_TITLES:Record<string,string>={'18':'Транспорт при отправлении / прибытии','21':'Активный транспорт на границе','35':'Вес брутто и вес нетто','22':'Валюта, общая сумма по счёту и курс'};
export const GRAPH_NOTES:Record<string,string>={'2':'он же продавец для ДТС','8':'он же покупатель для ДТС'};
export const DATA_TABS:Tab[]=['parties','transport','goods','costs'];

/** Tooltip of a locked tab: what to do to open it (prod design system, Tabs). */
export function lockedReason(tab:Tab,session:Pick<Session,'phase'>&Partial<Pick<Session,'access'>>):string|undefined {
  if(tab==='documents')return undefined;
  if(!REVIEWED_PHASES.includes(session.phase))return 'Загрузите и распознайте документы на вкладке «Документы»';
  if(tab==='questions')return undefined;
  if(session.access?.graphs==='locked')return session.access.reason??'Ответьте на вопросы на вкладке «Вопросы»';
  return tab==='result'?'Исправьте ошибки и ответьте на вопросы «Требуется проверка»':undefined;
}
