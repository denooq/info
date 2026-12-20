import React,{useEffect,useRef,useState} from 'react';
import {createPortal} from 'react-dom';

export type NotificationKind='error'|'warning'|'success'|'info';

/** Messages closed by the user: they stay closed while their key (id and text) is unchanged. */
const dismissed=new Set<string>();

/** The stack starts under the tab bar, so the tabs stay clickable; once the tabs scroll away it moves up to the corner. */
function place(host:HTMLElement):void {
  const tabs=document.querySelector('.dt-tabs');const bottom=tabs?tabs.getBoundingClientRect().bottom:0;
  const top=Math.max(16,Math.round(bottom)+12);host.style.top=`${top}px`;host.style.maxHeight=`calc(100vh - ${top+16}px)`;
}

function stack():HTMLElement {
  let host=document.getElementById('notifications');
  if(!host){
    const created=document.createElement('div');created.id='notifications';created.className='notifications';document.body.append(created);host=created;
    const update=()=>place(created);window.addEventListener('scroll',update,{passive:true});window.addEventListener('resize',update);
  }
  place(host);
  return host;
}

/** `notification-autohide` of the design system: results 5 s, errors and warnings 10 s. */
const AUTOHIDE:Record<NotificationKind,number>={success:5000,info:5000,error:10000,warning:10000};

const ICONS:Record<NotificationKind,string>={error:'!',warning:'!',success:'✓',info:'i'};

/**
 * Design-system Notification: every error, warning and result is a block at the top right, under the tabs, over the content.
 * Several messages stack, the newest on top. Success and info disappear after 5 seconds, errors and warnings after 10;
 * the time stops while the pointer or the focus is on the message (WCAG 2.2.1). A message with an action button stays
 * until closed. A message about a field opens the field on click. The check ID is shown in small print.
 *
 * Declarative: the message is shown while the component is rendered. `id` identifies the message, so a closed message
 * does not come back on the next render; pass the text in `id` when a new text must show again.
 */
export function Notification({kind,id,children,code,onOpen,className}:{kind:NotificationKind;id:string;children:React.ReactNode;code?:string;onOpen?:()=>void;className?:string}) {
  const [closed,setClosed]=useState(()=>dismissed.has(id));const [paused,setPaused]=useState(false);const box=useRef<HTMLDivElement>(null);
  useEffect(()=>{setClosed(dismissed.has(id));},[id]);
  const close=()=>{dismissed.add(id);setClosed(true);};
  useEffect(()=>{
    // An action («Повторить», «Распределить») must not disappear with its message.
    if(closed||paused||box.current?.querySelector('.notification-body button'))return;
    const timer=window.setTimeout(close,AUTOHIDE[kind]);return()=>window.clearTimeout(timer);
  },[kind,id,closed,paused]);
  if(closed)return null;
  const open=onOpen?{onClick:(e:React.MouseEvent)=>{if((e.target as HTMLElement).closest('button,a,summary,input,select'))return;onOpen();},onKeyDown:(e:React.KeyboardEvent)=>{if(e.key==='Enter'&&e.target===e.currentTarget)onOpen();},tabIndex:0,role:'link' as const}:{};
  return createPortal(<div ref={box} className={`notification ${kind}${onOpen?' clickable':''}${className?` ${className}`:''}`} role={kind==='error'?'alert':'status'} data-notification={id}
    onMouseEnter={()=>setPaused(true)} onMouseLeave={()=>setPaused(false)} onFocus={()=>setPaused(true)} onBlur={event=>{if(!event.currentTarget.contains(event.relatedTarget as Node))setPaused(false);}}>
    <span className="notification-icon" aria-hidden="true">{ICONS[kind]}</span>
    <div className="notification-body" {...open}>{children}{code&&<small className="notification-code">{code}</small>}</div>
    <button type="button" className="notification-close" aria-label="Закрыть сообщение" onClick={close}>×</button>
  </div>,stack());
}

/** Moves the focus to a field by its element id (the field is on the current tab). */
export function focusElement(elementId:string) {
  const target=document.getElementById(elementId);if(!target)return;
  for(let node:HTMLElement|null=target;node;node=node.parentElement)if(node instanceof HTMLDetailsElement)node.open=true;
  if(!target.hasAttribute('tabindex')&&!/^(INPUT|SELECT|TEXTAREA|BUTTON|A)$/.test(target.tagName))target.tabIndex=-1;
  target.scrollIntoView({behavior:'smooth',block:'center'});target.focus({preventScroll:true});
}

/**
 * Error of one field: the field keeps its red state and the text goes to a Notification that opens the field.
 * A hidden copy of the text stays next to the field for screen readers (`aria-describedby`).
 */
export function FieldError({fieldId,label,message,code,kind='error'}:{fieldId:string;label?:string;message:string;code?:string;kind?:'error'|'warning'}) {
  return <><span className="visually-hidden" id={`${fieldId}-error`}>{message}</span>
    <Notification kind={kind} id={`${fieldId}|${message}`} code={code} onOpen={()=>focusElement(fieldId)}>{label&&<b>{label}. </b>}{message}</Notification></>;
}
