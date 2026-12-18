import React from 'react';
import {useConfirm} from './Modal';

/**
 * UI-06 repeating group (design system): a section with a grey head — «+» on the left adds a record, the group title,
 * the number of records on the right. Each record is a row of fields with «×»; removing a filled record asks in a Modal.
 * An empty group shows the hint inside the section. The graph text is built by the server from the records.
 */
export function RepeatingGroup<T extends {id:string}>({title,records,busy,addLabel,emptyHint,invalid=false,onAdd,onRemove,filled,describe,children}:{
  title:string;records:T[];busy:boolean;addLabel?:string;emptyHint?:string;invalid?:boolean;
  onAdd:()=>void;onRemove:(record:T)=>void;filled:(record:T)=>boolean;describe:(record:T,index:number)=>string;
  children:(record:T,index:number)=>React.ReactNode;
}) {
  const [modal,confirm]=useConfirm();
  async function remove(record:T,index:number){
    if(filled(record)&&!await confirm({title:'Удалить запись?',body:`${title}: ${describe(record,index)} будет удалена.`,confirm:'Удалить',danger:true}))return;
    onRemove(record);
  }
  return <section className={`package-section repeating-group${invalid?' has-error':''}`} aria-label={title}>{modal}
    <div className="package-section-head">
      <button type="button" className="package-plus" disabled={busy} aria-label={addLabel??`Добавить: ${title}`} title="Добавить запись" onClick={onAdd}>+</button>
      <b>{title}</b><span className="package-count">{records.length}</span>
    </div>
    {(records.length>0||emptyHint)&&<div className="package-section-body">
      {records.map((record,index)=><div className="package-row repeating-row" key={record.id}>
        {children(record,index)}
        <button type="button" className="icon-button" disabled={busy} aria-label={`Удалить: ${describe(record,index)}`} onClick={()=>void remove(record,index)}>×</button>
      </div>)}
      {records.length===0&&emptyHint&&<span className="field-hint package-empty">{emptyHint}</span>}
    </div>}
  </section>;
}

/**
 * Conditional field (design system, «Условные поля»): while the condition is not met the field is shown grey and
 * unavailable with an empty value, and a Tooltip names the condition.
 */
export function ConditionalField({available,condition,children}:{available:boolean;condition:string;children:React.ReactNode}) {
  if(available)return <>{children}</>;
  return <fieldset className="conditional-field is-unavailable" disabled title={condition} aria-describedby={undefined}>
    <span className="visually-hidden">{condition}</span>{children}
  </fieldset>;
}
