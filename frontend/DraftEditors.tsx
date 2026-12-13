import {useState} from 'react';
import {domId} from './FieldRow';
import type {Entity,Session} from './types';
export function SplitEditor({row,session,busy,onSave}:{row:Entity;session:Session;busy:boolean;onSave:(b:Record<string,unknown>)=>Promise<void>}) {
  const [lines,setLines]=useState<string[]>([]); const ids=row.sourceLineIds as string[];
  return <details className="split-editor"><summary>Разделить исходные строки на товары</summary><p className="muted">Выберите строки для нового товара. Массы и стоимости обеих групп нужно будет заполнить и подтвердить заново.</p>{ids.map(id=><label className="reference-line" key={id}><input type="checkbox" checked={lines.includes(id)} onChange={e=>setLines(e.target.checked?[...lines,id]:lines.filter(l=>l!==id))}/>{session.draft.sourceLines[id]?.quote || id}</label>)}<button className="secondary" disabled={busy || lines.length===0 || lines.length===ids.length} onClick={()=>void onSave({scope:'goods',action:'split',id:row.id,sourceLineIds:lines})}>Отделить выбранные строки</button></details>;
}
export function AllocationEditor({row,session,busy,onSave}:{row:Entity;session:Session;busy:boolean;onSave:(b:Record<string,unknown>)=>Promise<void>}) {
  const [values,setValues]=useState<Record<string,string>>((row.allocations as Record<string,string>)||{});
  return <div className="allocation-editor"><h4>Ручные доли в валюте расхода</h4>{(row.goodsIds as string[]).map(id=><label key={id}>Товар {session.draft.goods.findIndex(g=>g.id===id)+1}<input inputMode="decimal" value={values[id]||''} onChange={e=>setValues({...values,[id]:e.target.value})}/></label>)}<button className="secondary" disabled={busy} onClick={()=>void onSave({scope:'cost',action:'allocations',id:row.id,allocations:values})}>Сохранить доли</button></div>;
}
