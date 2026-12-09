import {FieldRow,required} from './FieldRow';
import {tariffFieldVisible} from './TariffInfo';
import {AllocationEditor} from './DraftEditors';
import type {Entity,Field,FieldChange,Registry,Session} from './types';

type Props={session:Session;registry:Registry;busy:boolean;goods:Entity|undefined;showValidationErrors:boolean;onChange:(c:FieldChange)=>Promise<void>;onEntity:(b:Record<string,unknown>)=>Promise<void>};

const INACTIVE_GRAPHS=new Set(['3','4','7','10','13','27','28','40','48','49','50','51','52','53']);

/** Calculation inputs that are not part of any review graph: tariff confirmation, excise, statistical corrections, DTS costs and payments. */
export function calculationParameters(registry:Registry):Field[] {
  const reviewIds=new Set(registry.graphs?.graphs.filter(g=>g.calculationStage==='review'&&g.fillMode!=='not_applicable').flatMap(g=>g.fieldBindings)??[]);
  return registry.fields.fields.filter(f=>['declaration','goods'].includes(f.scope)&&!reviewIds.has(f.id)&&!f.acquisition.includes('calculated')&&f.id!=='goods.sourceLineIds'&&f.id!=='declaration.calculationDate'&&!f.id.startsWith('declaration.dts')&&!(f.dtGraphs.length>0&&f.dtGraphs.every(id=>INACTIVE_GRAPHS.has(id))));
}

/** «Параметры расчёта» block of the review page; everything the calculation needs beyond the graphs is entered here. */
export function CalculationInputs({session,registry,busy,goods,showValidationErrors,onChange,onEntity}:Props) {
  const parameters=calculationParameters(registry);
  const fields=(list:Field[],row:Record<string,unknown>,id:string|null)=><div className="fields-grid">{list.filter(f=>tariffFieldVisible(f,row)&&(typeof f.requiredWhen==='boolean'||required(f.requiredWhen,row))).map(f=><FieldRow key={f.id} field={f} row={row} entityId={id} session={session} registry={registry} busy={busy} onChange={onChange} showValidationErrors={showValidationErrors}/>)}</div>;
  const collection=(scope:'cost'|'payment',title:string,rows:Entity[])=><div className="calculation-inputs-group" id={`section-${scope}`}><div className="section-heading"><h3>{title}</h3><button className="secondary" disabled={busy} onClick={()=>void onEntity({scope,action:'add'})}>Добавить</button></div>{rows.map((row,i)=><article className="entity-block" key={row.id}><div className="entity-heading"><h4>{title} · {i+1}</h4><button className="text-button" disabled={busy} onClick={()=>void onEntity({scope,action:'remove',id:row.id})}>Удалить</button></div>{fields(registry.fields.fields.filter(f=>f.scope===scope),row,row.id)}{scope==='cost'&&row.allocationBasis==='manual'&&<AllocationEditor row={row} session={session} busy={busy} onSave={onEntity}/>}</article>)}</div>;
  const goodsIndex=goods?session.draft.goods.findIndex(row=>row.id===goods.id):-1;
  return <section className="form-section calculation-inputs" id="section-calculation-inputs" aria-labelledby="calculation-inputs-heading"><h2 id="calculation-inputs-heading">Параметры расчёта</h2>
    <p className="muted">Данные, которые нужны для расчёта платежей помимо граф. После «К расчёту» расчёт выполняется сразу.</p>
    {goods&&<div className="calculation-inputs-group" id={`calculation-goods-${goods.id}`}><h3>Товар {goodsIndex+1}</h3>{fields(parameters.filter(f=>f.scope==='goods'),goods,goods.id)}</div>}
    {collection('cost','Расходы ДТС',session.draft.costs)}
    <div className="calculation-inputs-group" id="section-declaration-payments">{fields(parameters.filter(f=>f.scope==='declaration'),session.draft.declaration,null)}</div>
    {session.draft.declaration.paymentFactsAvailable===true&&collection('payment','Фактическая уплата',session.draft.payments)}
  </section>;
}
