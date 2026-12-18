import React,{useCallback,useEffect,useRef,useState} from 'react';
import {createPortal} from 'react-dom';

export type ConfirmOptions={title:string;body?:React.ReactNode;confirm:string;cancel?:string;danger?:boolean};

/**
 * Design-system Modal: a centred window over a dim backdrop with a title, text and buttons
 * (cancel on the left, the main action on the right, `danger` for deletion). Esc and «Отмена» close it,
 * the focus stays inside the window. Replaces the system window.confirm.
 */
export function Modal({options,onClose}:{options:ConfirmOptions;onClose:(confirmed:boolean)=>void}) {
  const panel=useRef<HTMLDivElement>(null);const main=useRef<HTMLButtonElement>(null);
  const titleId=useRef(`modal-title-${Math.random().toString(36).slice(2)}`).current;
  useEffect(()=>{const before=document.activeElement as HTMLElement|null;main.current?.focus();return()=>before?.focus?.();},[]);
  function keyDown(e:React.KeyboardEvent){
    if(e.key==='Escape'){e.preventDefault();onClose(false);return;}
    if(e.key!=='Tab')return;
    const buttons=[...(panel.current?.querySelectorAll<HTMLElement>('button:not([disabled])')??[])];if(buttons.length===0)return;
    const first=buttons[0];const last=buttons[buttons.length-1];
    if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus();}else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus();}
  }
  return createPortal(<div className="modal-backdrop" onMouseDown={e=>{if(e.target===e.currentTarget)onClose(false);}}>
    <div ref={panel} className="modal" role="dialog" aria-modal="true" aria-labelledby={titleId} onKeyDown={keyDown}>
      <h2 id={titleId} className="modal-title">{options.title}</h2>
      {options.body!=null&&<div className="modal-body">{options.body}</div>}
      <div className="modal-actions">
        <button type="button" className="secondary" onClick={()=>onClose(false)}>{options.cancel??'Отмена'}</button>
        <button ref={main} type="button" className={options.danger?'danger':'primary'} onClick={()=>onClose(true)}>{options.confirm}</button>
      </div>
    </div>
  </div>,document.body);
}

/** `const [modal, confirm] = useConfirm();` — render `modal`, `await confirm({...})` resolves to true on the main action. */
export function useConfirm():[React.ReactNode,(options:ConfirmOptions)=>Promise<boolean>] {
  const [open,setOpen]=useState<{options:ConfirmOptions;resolve:(value:boolean)=>void}|null>(null);
  const confirm=useCallback((options:ConfirmOptions)=>new Promise<boolean>(resolve=>setOpen({options,resolve})),[]);
  const modal=open?<Modal options={open.options} onClose={value=>{open.resolve(value);setOpen(null);}}/>:null;
  return [modal,confirm];
}
