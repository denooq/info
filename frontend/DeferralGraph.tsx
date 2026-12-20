import React,{useEffect,useState} from 'react';
import {ConditionalField,RepeatingGroup} from './RepeatingGroup';
import type {FieldChange,Session} from './types';

type Row={id:string;date:string};
const parse=(list:unknown):Row[]=>(Array.isArray(list)?list:[]).map((date,index)=>({id:`deadline-${index}`,date:String(date??'')}));

/**
 * Graph 48 (DT-B-48 §8): «Вид отсроченного платежа *» and the group «Сроки отсрочки или рассрочки», a record is
 * one deadline. Grey until the question «Отсрочка или рассрочка платежей» says deferral or instalment
 * (`declaration.deferment`); the decision itself is a document of graph 44 (VAL-B-01).
 */
export function DeferralGraph({session,busy,onChange}:{session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const d=session.draft.declaration;const available=d.deferment===true;
  const [code,setCode]=useState(String(d.deferredPaymentCode??''));
  const [rows,setRows]=useState<Row[]>(()=>parse(d.deferredDeadlines));
  useEffect(()=>setCode(String(d.deferredPaymentCode??'')),[d.deferredPaymentCode]);
  useEffect(()=>setRows(parse(d.deferredDeadlines)),[JSON.stringify(d.deferredDeadlines)]);
  const issues=[...new Set(session.validation.errors.filter(e=>e.address==='graph/48/_'||e.address.startsWith('declaration/_/deferred')).map(e=>e.message))];
  const save=(next:Row[])=>{setRows(next);void onChange({fieldId:'declaration.deferredDeadlines',entityId:null,value:next.map(row=>row.date).filter(Boolean)});};
  // Graph 48 opens with «Да» to the deferral question and is hidden otherwise.
  if(!available)return null;
  return <div className={`deferral-graph${issues.length?' has-error':''}`} id="graph-48" data-address="graph/48/_">
    <h3>Отсрочка или рассрочка платежей (графа 48)</h3>
    <ConditionalField available={available} condition="Доступно при решении об отсрочке в графе 44">
      <label className="deferral-code">Вид отсроченного платежа *<input value={available?code:''} inputMode="numeric" maxLength={4} disabled={busy||!available}
        onChange={e=>setCode(e.target.value.replace(/\D/g,''))} onBlur={()=>{if(code!==String(d.deferredPaymentCode??''))void onChange({fieldId:'declaration.deferredPaymentCode',entityId:null,value:code||null});}}/></label>
      <RepeatingGroup title="Сроки отсрочки или рассрочки" records={available?rows:[]} busy={busy||!available} invalid={issues.length>0}
        onAdd={()=>setRows(current=>[...current,{id:`deadline-new-${Date.now()}`,date:''}])}
        onRemove={record=>save(rows.filter(row=>row.id!==record.id))}
        filled={record=>record.date!==''}
        describe={(record,index)=>record.date||`срок ${index+1}`}>
        {record=><label className="deferral-date">Срок уплаты *<input type="date" value={record.date} disabled={busy}
          onChange={e=>{const date=e.target.value;const next=rows.map(row=>row.id===record.id?{...row,date}:row);save(next);}}/></label>}
      </RepeatingGroup>
    </ConditionalField>
    <div className="compact-error" role={issues.length?'alert':undefined}>{issues.length>0&&<span>{issues.join(' ')}</span>}</div>
  </div>;
}
