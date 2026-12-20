import React,{useEffect,useState} from 'react';
import {ConditionalField,RepeatingGroup} from './RepeatingGroup';
import type {CompactGraphValue,Entity,FieldChange,Session} from './types';

type Row={id:string;number:string;item:string};

const parse=(list:unknown):Row[]=>(Array.isArray(list)?list:[]).map((entry,index)=>{
  const text=String(entry??'');const cut=text.lastIndexOf('/');
  return {id:`previous-${index}`,number:cut<0?text:text.slice(0,cut),item:cut<0?'':text.slice(cut+1)};
});
const compose=(rows:Row[])=>rows.map(row=>`${row.number.trim()}/${row.item.trim()}`);

/**
 * Graph 40 (DT-40 §8, UI-06): the group «Предшествующие документы», a record is «Регистрационный номер *» and
 * «Номер товара *». Grey and empty until graph 37 names a previous procedure other than 00 (RULE-40-01).
 * The whole list is saved after each change of a record; the summary under the group is the printed text.
 */
export function PreviousDocsGraph({item,goods,session,busy,onChange}:{item:CompactGraphValue;goods:Entity;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const saved=goods.previousDocuments;const [rows,setRows]=useState<Row[]>(()=>parse(saved));
  useEffect(()=>setRows(parse(saved)),[JSON.stringify(saved)]);
  const previous=String(goods.previousProcedure??'');const available=previous!==''&&previous!=='00';
  const issues=[...new Set(session.validation.errors.filter(e=>e.address===item.address||e.address===`goods/${goods.id}/previousDocuments`).map(e=>e.message))];
  const save=(next:Row[])=>{setRows(next);void onChange({fieldId:'goods.previousDocuments',entityId:String(goods.id),value:compose(next)});};
  const put=(id:string,key:'number'|'item',value:string)=>setRows(current=>current.map(row=>row.id===id?{...row,[key]:value}:row));
  return <div className={`previous-docs${issues.length?' has-error':''}`} data-address={`goods/${goods.id}/previousDocuments`}>
    <ConditionalField available={available} condition="Доступно при предшествующей процедуре в графе 37">
      <RepeatingGroup title="Предшествующие документы" records={available?rows:[]} busy={busy||!available} invalid={issues.length>0}
        onAdd={()=>setRows(current=>[...current,{id:`previous-new-${Date.now()}`,number:'',item:''}])}
        onRemove={record=>save(rows.filter(row=>row.id!==record.id))}
        filled={record=>record.number.trim()!==''||record.item.trim()!==''}
        describe={(record,index)=>record.number||`запись ${index+1}`}>
        {record=><>
          <label className="previous-docs-number">Регистрационный номер *<input value={record.number} disabled={busy} onChange={e=>put(record.id,'number',e.target.value)} onBlur={()=>save(rows)}/></label>
          <label className="previous-docs-item">Номер товара *<input value={record.item} inputMode="numeric" disabled={busy} onChange={e=>put(record.id,'item',e.target.value.replace(/\D/g,''))} onBlur={()=>save(rows)}/></label>
        </>}
      </RepeatingGroup>
    </ConditionalField>
    {item.value&&<p className="graph-hint">{item.value}</p>}
    <div className="compact-error" role={issues.length?'alert':undefined}>{issues.length>0&&<span>{issues.join(' ')}</span>}</div>
  </div>;
}
