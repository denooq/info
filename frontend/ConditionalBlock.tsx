import React,{useEffect,useState} from 'react';
import {useConfirm} from './Modal';

/**
 * Conditional block (UI-05 of the design system): a tick makes the details available; until then they are grey,
 * disabled and explain the condition in a tooltip. Unticking a filled block asks in a Modal, because its data are excluded.
 */
export function ConditionalBlock({id,label,checked,filled,condition,disabled=false,excluded,onToggle,children}:{
  id:string;label:string;checked:boolean;filled:boolean;condition:string;disabled?:boolean;
  /** What is excluded when the filled block is switched off, for the Modal («Особенность декларирования ПТД»). */
  excluded:string;onToggle:(checked:boolean)=>Promise<void>;children:React.ReactNode;
}) {
  const [modal,confirm]=useConfirm();const [saving,setSaving]=useState(false);
  // The tick shows at once; the server answer replaces it (a cancelled Modal or an error brings the old state back).
  const [shown,setShown]=useState(checked);useEffect(()=>setShown(checked),[checked]);
  async function toggle(next:boolean) {
    if(!next&&filled&&!await confirm({title:'Исключить данные?',body:<><p>Данные будут исключены:</p><ul><li>{excluded}</li></ul></>,confirm:'Исключить',danger:true}))return;
    setShown(next);setSaving(true);try{await onToggle(next);}catch{setShown(checked);}finally{setSaving(false);}
  }
  return <div className={`conditional-block${shown?' is-on':' is-off'}`} data-conditional={id}>{modal}
    <label className="conditional-toggle"><input type="checkbox" id={id} checked={shown} disabled={disabled||saving} onChange={event=>void toggle(event.target.checked)}/>{label}</label>
    <fieldset className="conditional-details" disabled={!shown||disabled} aria-disabled={!shown||undefined} title={shown?undefined:condition}>{children}</fieldset>
  </div>;
}
