import {useEffect,useId,useLayoutEffect,useRef,useState,type TextareaHTMLAttributes} from 'react';
import {createPortal} from 'react-dom';

/** Textarea that grows with its text; Enter without Shift finishes single-line input like a text field. */
export function AutoTextarea({multiline=false,onKeyDown,...props}:TextareaHTMLAttributes<HTMLTextAreaElement>&{multiline?:boolean}) {
  const ref=useRef<HTMLTextAreaElement>(null);
  useLayoutEffect(()=>{const node=ref.current;if(!node)return;node.style.height='auto';node.style.height=`${node.scrollHeight+2}px`;},[props.value]);
  useEffect(()=>{const node=ref.current;if(!node||typeof ResizeObserver==='undefined')return;let width=node.clientWidth;
    const observer=new ResizeObserver(()=>{if(node.clientWidth===width)return;width=node.clientWidth;node.style.height='auto';node.style.height=`${node.scrollHeight+2}px`;});observer.observe(node);return()=>observer.disconnect();},[]);
  return <textarea ref={ref} rows={1} {...props} className={`auto-textarea${props.className?` ${props.className}`:''}`} onKeyDown={event=>{if(!multiline&&event.key==='Enter'&&!event.shiftKey){event.preventDefault();event.currentTarget.blur();}onKeyDown?.(event);}}/>;
}

/** One document value; `proposed`/`note` describe a rejected AI candidate, `pickLabel` names its button. */
export type SourceRow={key:string;document:string;files?:{label:string;href:string|null}[];value:string;current:boolean;link?:{href:string;label:string};onPick?:()=>void;proposed?:string;note?:string;pickLabel?:string};

/**
 * Blue round button inside a field: a click opens a panel across the whole graph row with the documents the value
 * was found in. "Изменить" puts that document's value into the field. Hover does nothing.
 */
export function SourceButton({rows,disabled=false,label='Источники значения'}:{rows:SourceRow[];disabled?:boolean;label?:string}) {
  const [host,setHost]=useState<Element|null>(null);const open=host!==null;const panel=useRef<HTMLDivElement>(null);const button=useRef<HTMLButtonElement>(null);const id=useId();
  // A field of a graph's own table (a block window, several fields of one graph) gets the panel right under it, from its
  // label to the end of its input; a cell of an entity table gets it under the whole table row; a graph with one value gets it at the end of the graph row.
  const anchor=()=>{const node=button.current;const row=node?.closest('.field-row');const own=row&&!row.closest('.compact-controls.single')&&row.closest('.graph-row')?row:null;
    return node?.closest('.entity-table-row')??own??node?.closest('.graph-row')??row??node?.parentElement??null;};
  const setOpen=(value:boolean|((current:boolean)=>boolean))=>{const next=typeof value==='function'?value(open):value;setHost(next?anchor():null);};
  useEffect(()=>{
    if(!open)return;
    const away=(event:MouseEvent)=>{const target=event.target as Node;if(panel.current?.contains(target)||button.current?.contains(target))return;setOpen(false);};
    const key=(event:KeyboardEvent)=>{if(event.key==='Escape'){setOpen(false);button.current?.focus();}};
    document.addEventListener('mousedown',away);document.addEventListener('keydown',key);
    return()=>{document.removeEventListener('mousedown',away);document.removeEventListener('keydown',key);};
  },[open]);
  if(rows.length===0)return null;
  return <>
    <button ref={button} type="button" className="source-button" aria-label={label} aria-expanded={open} aria-controls={open?id:undefined} onClick={()=>setOpen(value=>!value)}>
      <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true"><path d="M3 9L9 3M4.5 3H9v4.5" fill="none" stroke="#fff" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"/></svg>
    </button>
    {host&&createPortal(<div ref={panel} id={id} className="source-panel" role="dialog" aria-label={label}>
      <div className="source-panel-head"><span>Значение в документах</span><button type="button" className="source-panel-close" aria-label="Закрыть" onClick={()=>setOpen(false)}>×</button></div>
      <table className="source-table"><thead><tr><th>Документ</th><th>Значение в документе</th><th><span className="visually-hidden">Действие</span></th></tr></thead>
        <tbody>{rows.map(row=><tr key={row.key} className={row.current?'is-current':''}><td className="source-document">{row.files&&row.files.length>0?row.files.map((file,index)=><span key={file.label}>{index>0&&', '}{file.href?<a href={file.href} target="_blank" rel="noopener">{file.label}</a>:file.label}</span>):row.document}{row.link&&<><br/><a href={row.link.href} target="_blank" rel="noreferrer">{row.link.label}</a></>}</td><td className="source-value">{row.value}{row.proposed!==undefined&&<span className="source-proposed">Предложено: {row.proposed}</span>}{row.note&&<span className="source-proposed">{row.note}</span>}</td>
          <td className="source-action">{row.current?<span className="source-current">В поле</span>:row.onPick?<button type="button" className="source-pick" disabled={disabled} onClick={()=>{row.onPick?.();setOpen(false);}}>{row.pickLabel??'Изменить'}</button>:null}</td></tr>)}</tbody></table>
    </div>,host)}
  </>;
}

export type SelectOption={value:string;label:string};

/** Dropdown with search by code or name for long catalogs; free text is kept only when `allowText` is set. */
export function SearchSelect({id,value,options,disabled=false,placeholder='Выберите значение',allowText=false,invalid=false,onSelect,describedBy}:{id:string;value:string;options:SelectOption[];disabled?:boolean;placeholder?:string;allowText?:boolean;invalid?:boolean;onSelect:(value:string)=>void;describedBy?:string}) {
  const current=options.find(option=>option.value===value);const shown=current?current.label:value;
  const [query,setQuery]=useState(shown);const [open,setOpen]=useState(false);const [active,setActive]=useState(0);const box=useRef<HTMLDivElement>(null);
  useEffect(()=>{if(!open)setQuery(shown);},[shown,open]);
  const needle=query.trim().toLocaleLowerCase('ru-RU');
  const filtered=(open&&needle&&needle!==shown.toLocaleLowerCase('ru-RU')?options.filter(option=>option.label.toLocaleLowerCase('ru-RU').includes(needle)||option.value.toLocaleLowerCase('ru-RU').startsWith(needle)):options).slice(0,200);
  function choose(option:SelectOption|undefined){setOpen(false);if(!option){if(allowText&&query.trim()!==shown)onSelect(query.trim());else setQuery(shown);return;}setQuery(option.label);if(option.value!==value)onSelect(option.value);}
  useEffect(()=>{if(!open)return;const away=(event:MouseEvent)=>{if(!box.current?.contains(event.target as Node))choose(undefined);};document.addEventListener('mousedown',away);return()=>document.removeEventListener('mousedown',away);});
  return <div className={`search-select${open?' is-open':''}`} ref={box}>
    <input id={id} role="combobox" aria-expanded={open} aria-autocomplete="list" aria-controls={`${id}-options`} aria-invalid={invalid} aria-describedby={describedBy} autoComplete="off" disabled={disabled} placeholder={placeholder} value={query}
      onFocus={event=>{setOpen(true);setActive(0);event.currentTarget.select();}} onClick={()=>{if(!open){setOpen(true);setActive(0);}}} onChange={event=>{setQuery(event.target.value);setOpen(true);setActive(0);}}
      onKeyDown={event=>{if(event.key==='ArrowDown'){event.preventDefault();setOpen(true);setActive(index=>Math.min(index+1,filtered.length-1));}else if(event.key==='ArrowUp'){event.preventDefault();setActive(index=>Math.max(index-1,0));}else if(event.key==='Enter'){event.preventDefault();choose(open?filtered[active]:undefined);}else if(event.key==='Escape'){setOpen(false);setQuery(shown);}else if(event.key==='Tab'&&open)choose(needle&&filtered.length===1?filtered[0]:undefined);}}/>
    {open&&!disabled&&<ul className="search-select-options" id={`${id}-options`} role="listbox">{filtered.length===0?<li className="search-select-empty">Совпадений нет</li>:filtered.map((option,index)=><li key={option.value} role="option" aria-selected={option.value===value} className={index===active?'is-active':''} onMouseDown={event=>{event.preventDefault();choose(option);}}>{option.label}</li>)}</ul>}
  </div>;
}

export type MultiOption={value:string;label:string;exclusive?:boolean};

/**
 * Dropdown list with search and ticks; the closed field shows the chosen values as tags. An exclusive option
 * (shown first, under a line) clears the others, and any other option clears it.
 */
export function MultiSelect({id,label,values,options,disabled=false,invalid=false,placeholder='Выберите значения',describedBy,onChange}:{id:string;label:string;values:string[];options:MultiOption[];disabled?:boolean;invalid?:boolean;placeholder?:string;describedBy?:string;onChange:(next:string[])=>void}) {
  const [open,setOpen]=useState(false);const [query,setQuery]=useState('');const box=useRef<HTMLDivElement>(null);const field=useRef<HTMLButtonElement>(null);
  useEffect(()=>{
    if(!open)return;
    const away=(event:MouseEvent)=>{if(!box.current?.contains(event.target as Node))setOpen(false);};
    const key=(event:KeyboardEvent)=>{if(event.key==='Escape'){setOpen(false);field.current?.focus();}};
    document.addEventListener('mousedown',away);document.addEventListener('keydown',key);
    return()=>{document.removeEventListener('mousedown',away);document.removeEventListener('keydown',key);};
  },[open]);
  const needle=query.trim().toLocaleLowerCase('ru-RU');
  const shown=options.filter(option=>!needle||option.label.toLocaleLowerCase('ru-RU').includes(needle));
  const selected=options.filter(option=>values.includes(option.value));
  function toggle(option:MultiOption){
    if(values.includes(option.value))onChange(values.filter(value=>value!==option.value));
    else if(option.exclusive)onChange([option.value]);
    else onChange([...values.filter(value=>!options.find(o=>o.value===value)?.exclusive),option.value]);
  }
  return <div className={`multi-select${open?' is-open':''}${invalid?' is-invalid':''}`} ref={box}>
    <button ref={field} type="button" id={id} className="multi-select-field" aria-haspopup="true" aria-expanded={open} aria-label={`${label}: ${selected.map(option=>option.label).join(', ')||placeholder}`} aria-invalid={invalid} aria-describedby={describedBy} disabled={disabled} onClick={()=>{setOpen(current=>!current);setQuery('');}}>
      {selected.length===0?<span className="multi-select-placeholder">{placeholder}</span>:selected.map(option=><span className="multi-select-tag" key={option.value}>{option.label}</span>)}
    </button>
    {open&&!disabled&&<div className="multi-select-panel">
      <input className="multi-select-search" autoFocus placeholder="Поиск..." aria-label={`Поиск: ${label}`} value={query} onChange={event=>setQuery(event.target.value)}/>
      <div className="multi-select-options" role="group" aria-label={label}>
        {shown.length===0&&<span className="multi-select-empty">Совпадений нет</span>}
        {shown.map(option=><label key={option.value} className={`multi-select-option${option.exclusive?' is-exclusive':''}`}>
          <input type="checkbox" checked={values.includes(option.value)} onChange={()=>toggle(option)}/><span>{option.label}</span>
        </label>)}
      </div>
    </div>}
  </div>;
}
