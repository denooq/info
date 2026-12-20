import {questionId} from './QuestionsTab';
import {domId,roles} from './FieldRow';
import {PAIRED_GRAPHS,tabOfError} from './tabs';
import type {Registry,Session} from './types';
import {Notification} from './Notification';

type Issue=Session['validation']['errors'][number];
const sections:Record<string,{id:string;label:string}>={
  fact:{id:'section-questions',label:'Опросник'},
  declaration:{id:'section-declaration',label:'Поставка и ДТС'},party:{id:'section-party',label:'Участники'},parties:{id:'section-party',label:'Участники'},
  goods:{id:'section-goods',label:'Товары'},transport:{id:'section-transport',label:'Транспорт'},transports:{id:'section-transport',label:'Транспорт'},
  package:{id:'section-package',label:'Грузовые места'},packages:{id:'section-package',label:'Грузовые места'},document:{id:'section-document',label:'Документы'},documents:{id:'section-document',label:'Документы'},
  cost:{id:'section-cost',label:'Компоненты ДТС'},costs:{id:'section-cost',label:'Компоненты ДТС'},rate:{id:'section-rate',label:'Курсы валют'},rates:{id:'section-rate',label:'Курсы валют'},payment:{id:'section-payment',label:'Фактическая уплата'},payments:{id:'section-payment',label:'Фактическая уплата'},keden:{id:'section-keden',label:'Параметры XML'},
};
function issueAddress(issue:Issue,session:Session,registry:Registry):string {
  const [scope,id]=issue.address.split('/');
  if(issue.code==='COST_APPLICABILITY' && scope==='cost') {
    const cost=session.draft.costs.find(c=>c.id===id);const key=`${cost?.kind}Applicable`;
    if(registry.fields.fields.some(f=>f.id===`declaration.${key}`))return `declaration/_/${key}`;
  }
  return issue.address;
}
function issueLabel(address:string,session:Session,registry:Registry):string {
  const [scope,id,key]=address.split('/');const field=registry.fields.fields.find(f=>f.id===`${scope}.${key}`);
  if(scope==='graph'){const g=registry.graphs?.graphs.find(g=>g.id===id);const index=session.draft.goods.findIndex(g=>g.id===key);return `Графа ${id} · ${g?.title??'Проверка данных'}${index>=0?` · товар ${index+1}`:''}`;}
  let context=sections[scope]?.label || 'Проверка данных';
  const collection=registry.fields.scopes[scope]?.collection;
  if(collection && id) {
    const rows=session.draft[collection as keyof Session['draft']];
    if(Array.isArray(rows)) {
      const index=rows.findIndex(row=>row.id===id);
      if(index>=0)context=scope==='party'?roles[String(rows[index].role)] || context:scope==='document'?`${registry.fields.requiredDocuments?.find(required=>required.kind===rows[index].kind)?.label || 'Документ'} · ${rows[index].kind || index+1}`:`${context} · ${index+1}`;
    }
  }
  return field?`${context} · ${field.label}`:context;
}
export function focusReviewIssue(issue:Issue,session:Session,registry:Registry):void {
  const address=issueAddress(issue,session,registry);
  const [scope,entityId]=address.split('/');
  const goodsId=scope==='goods'?entityId:scope==='graph'&&address.split('/')[2]!=='_'?address.split('/')[2]:null;
  // The field may be on another tab: open it first, then scroll once it is rendered.
  window.dispatchEvent(new CustomEvent('customs-open-tab',{detail:tabOfError(issue)}));
  window.setTimeout(()=>{
  const quota=/^goods\/([^/]+)\/hasQuota$/.exec(address);
  const target=(scope==='fact'?document.getElementById(questionId(address.slice(5))):quota?document.getElementById(questionId(`quota:${quota[1]}`)):null) || document.getElementById(domId(address)) || document.getElementById(`graph-${PAIRED_GRAPHS[issue.graphId??'']??issue.graphId??''}`) || document.getElementById(`calculation-goods-${entityId}`) || document.getElementById(sections[scope]?.id || 'section-declaration');
  if(!target)return;
  for(let node:HTMLElement|null=target;node;node=node.parentElement)if(node instanceof HTMLDetailsElement)node.open=true;
  if(!target.hasAttribute('tabindex') && !/^(INPUT|SELECT|TEXTAREA|BUTTON|A)$/.test(target.tagName))target.tabIndex=-1;
  target.scrollIntoView({behavior:'smooth',block:'center'});target.focus({preventScroll:true});
  },60);
}
/** Checks shown only as the state of the graph, without a notification (DT-02 §8: «расхождение источников»). */
export const QUIET_CODES=['SOURCE_CONFLICT'];

/**
 * Validation results as design-system Notifications: one message per place (graph, field or row), error or warning by
 * the check level, the check code in small print; a click opens the place, switching the tab when needed.
 */
export function ValidationNotifications({issues,session,registry}:{issues:Issue[];session:Session;registry:Registry}) {
  const groups=new Map<string,{issue:Issue;messages:Set<string>;warning:boolean}>();
  for(const issue of issues) {
    if(QUIET_CODES.includes(issue.code))continue;
    const address=issueAddress(issue,session,registry);const group=groups.get(address)||{issue,messages:new Set<string>(),warning:true};
    group.messages.add(issue.message);group.warning&&=issue.severity==='warning';groups.set(address,group);
  }
  return <>{[...groups].map(([address,group])=>{const text=[...group.messages].join(' ');
    return <Notification key={address} kind={group.warning?'warning':'error'} id={`${address}|${text}`} code={group.issue.code} onOpen={()=>focusReviewIssue(group.issue,session,registry)}><b>{issueLabel(address,session,registry)}. </b>{text}</Notification>;})}</>;
}
