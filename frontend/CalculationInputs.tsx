import {FieldRow,required} from './FieldRow';
import {tariffFieldVisible} from './TariffInfo';
import {AllocationEditor} from './DraftEditors';
import type {Entity,Field,FieldChange,Registry,Session} from './types';
import {FactAnswer} from './QuestionsTab';
import {DeferralGraph} from './DeferralGraph';

type Base={session:Session;registry:Registry;busy:boolean;showValidationErrors:boolean;onChange:(c:FieldChange)=>Promise<void>};

/** Goods flags set by the questions of block «Марки и маркировка» and graph 39 (Facts), not by a field. */
const ANSWERED_BY_QUESTIONS=['goods.hasExciseStamps','goods.hasMarking','goods.isTraceable','goods.hasQuota'];
const INACTIVE_GRAPHS=new Set(['3','4','7','10','13','27','28','40','49','50','51','52','53']);

/** Calculation inputs that are not part of any review graph: tariff confirmation, excise, statistical corrections and fees. */
export function calculationParameters(registry:Registry):Field[] {
  // Fields a graph editor already shows (graph 31 blocks and their questions) and the answers of the questions are not repeated.
  const reviewIds=new Set([...(registry.graphs?.graphs.filter(g=>g.calculationStage==='review'&&g.fillMode!=='not_applicable').flatMap(g=>g.fieldBindings)??[]),
    ...(registry.editors?.graphs.flatMap(g=>(g as {typedBindings?:string[]}).typedBindings??[])??[]),...ANSWERED_BY_QUESTIONS]);
  return registry.fields.fields.filter(f=>['declaration','goods'].includes(f.scope)&&!reviewIds.has(f.id)&&!f.acquisition.includes('calculated')&&f.id!=='goods.sourceLineIds'&&f.id!=='declaration.calculationDate'&&!f.id.startsWith('declaration.dts')&&!(f.dtGraphs.length>0&&f.dtGraphs.every(id=>INACTIVE_GRAPHS.has(id))));
}

function visible(list:Field[],row:Record<string,unknown>):Field[] {
  return list.filter(f=>tariffFieldVisible(f,row)&&(typeof f.requiredWhen==='boolean'||required(f.requiredWhen,row)));
}

/** End of a goods block: tariff confirmation, excise and statistical corrections of this goods item. */
export function GoodsParameters({session,registry,busy,goods,showValidationErrors,onChange}:Base&{goods:Entity}) {
  const list=visible(calculationParameters(registry).filter(f=>f.scope==='goods'),goods);
  return <div className="goods-parameters" id={`calculation-goods-${goods.id}`}>
    {list.map(f=><FieldRow key={f.id} field={f} row={goods} entityId={goods.id} session={session} registry={registry} busy={busy} onChange={onChange} showValidationErrors={showValidationErrors}/>)}
  </div>;
}

/** Declaration-level calculation inputs (fees) except the payment question, which opens the payment block. */
export function DeclarationParameters({session,registry,busy,showValidationErrors,onChange}:Base) {
  const list=visible(calculationParameters(registry).filter(f=>f.scope==='declaration'&&f.id!=='declaration.paymentFactsAvailable'),session.draft.declaration);
  if(list.length===0)return null;
  return <div className="declaration-parameters" id="section-declaration-payments">{list.map(f=><FieldRow key={f.id} field={f} row={session.draft.declaration} entityId={null} session={session} registry={registry} busy={busy} onChange={onChange} showValidationErrors={showValidationErrors}/>)}</div>;
}

const COST_COLUMNS=['kind','direction','amount','currency','includedInPrice','allocationBasis'];
const PAYMENT_COLUMNS=['code','amount','source','documentNumber','date'];

/** A table of entities: one field per cell, the rest of the row's required fields on a line under it. */
function EntityTable({scope,rows,columns,session,registry,busy,showValidationErrors,onChange,onEntity,empty}:Base&{scope:'cost'|'payment';rows:Entity[];columns:string[];onEntity:(b:Record<string,unknown>)=>Promise<void>;empty:string}) {
  const fields=registry.fields.fields.filter(f=>f.scope===scope);
  const head=columns.map(key=>fields.find(f=>f.key===key)).filter((f):f is Field=>!!f);
  if(rows.length===0)return <p className="muted entity-empty">{empty}</p>;
  return <div className={`entity-table ${scope}-table`} role="table" aria-label={scope==='cost'?'Расходы':'Платёжные документы'} style={{['--columns' as string]:head.length}}>
    <div className="entity-table-row entity-table-head" role="row">{head.map(f=><span key={f.id} role="columnheader">{f.label}</span>)}<span role="columnheader"><span className="visually-hidden">Удалить</span></span></div>
    {rows.map((row,index)=>{
      const rest=visible(fields.filter(f=>!columns.includes(f.key)),row).filter(f=>f.id!=='cost.evidenceIds');
      return <div className="entity-table-row" role="row" key={row.id} id={`section-${scope}-${row.id}`}>
        {head.map(f=><div key={f.id} role="cell" className="entity-cell"><FieldRow field={f} row={row} entityId={row.id} session={session} registry={registry} busy={busy} onChange={onChange} showValidationErrors={showValidationErrors}/></div>)}
        <div role="cell"><button type="button" className="icon-button" disabled={busy} aria-label={`Удалить строку ${index+1}`} onClick={()=>void onEntity({scope,action:'remove',id:row.id})}>×</button></div>
        {rest.length>0&&<div className="entity-table-details" role="cell">{rest.map(f=><FieldRow key={f.id} field={f} row={row} entityId={row.id} session={session} registry={registry} busy={busy} onChange={onChange} showValidationErrors={showValidationErrors}/>)}</div>}
        {scope==='cost'&&row.allocationBasis==='manual'&&<div className="entity-table-details" role="cell"><AllocationEditor row={row} session={session} busy={busy} onSave={onEntity}/></div>}
      </div>;
    })}
  </div>;
}

export function CostsTable(props:Base&{onEntity:(b:Record<string,unknown>)=>Promise<void>}) {
  return <div className="costs" id="section-cost"><h3>Расходы ДТС</h3><EntityTable {...props} scope="cost" rows={props.session.draft.costs} columns={COST_COLUMNS} empty="Расходов нет. Добавьте перевозку, страхование и другие начисления или вычеты, если они есть."/></div>;
}

/** Graph B: the payment question; with "Да" the table of payment documents. */
export function PaymentsBlock(props:Base&{onEntity:(b:Record<string,unknown>)=>Promise<void>;onQuestion:(key:string)=>void}) {
  const {session,busy,onEntity}=props;
  const open=session.draft.declaration.paymentFactsAvailable===true;
  // The payment confirmation is the question «Есть подтверждение уплаты платежей?» of the «Опросник» tab.
  return <div className="payments" id="section-payment">
    <FactAnswer session={session} factKey="paid" label="Подтверждение уплаты:" onOpen={props.onQuestion}/>
    {open&&<><div className="graph-block-head"><h3>Платёжные документы</h3><button type="button" className="secondary" disabled={busy} onClick={()=>void onEntity({scope:'payment',action:'add'})}>+ Добавить платёж</button></div>
      <EntityTable {...props} scope="payment" rows={session.draft.payments} columns={PAYMENT_COLUMNS} empty="Добавьте платёжные документы, по которым уплачены платежи."/></>}
    <FactAnswer session={session} factKey="delay" label="Отсрочка или рассрочка:" onOpen={props.onQuestion}/>
    <DeferralGraph session={session} busy={busy} onChange={props.onChange}/>
  </div>;
}
