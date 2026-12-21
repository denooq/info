import React,{useState} from 'react';
import {TnvedSearch} from './TnvedSearch';
import {sourceFiles} from './sourceFiles';
import {Notification,focusElement} from './Notification';
import type {CompactGraphValue,Entity,FieldChange,Session} from './types';

export type TnvedRow={code:string;candidateId:string|null;current:boolean;valid:boolean;fullName:string;reason:string;confidence:number|null;rate:string|null;units:string|null;sourceUrl:string|null;page:number|null;evidenceIds:string[]};

/**
 * Graph 33 (UI-11, DT-TNVED «Карандаш»): the code and its name read-only; the pencil opens the table of up to five codes
 * (code, full name, reason, confidence, duty, additional units, source) with the search of the full catalogue below it.
 * Choosing a row saves at once; a manual choice is kept (the server does not overwrite it).
 */
export function TnvedGraph({item,goods,session,busy,extra,onChange,onAdvice}:{item:CompactGraphValue&{tnved?:TnvedRow[]};goods:Entity;session:Session;busy:boolean;extra?:React.ReactNode;onChange:(c:FieldChange)=>Promise<void>;onAdvice:()=>Promise<void>}) {
  const [open,setOpen]=useState(false);const [error,setError]=useState('');const [advising,setAdvising]=useState(false);
  const rows=item.tnved??[];const current=rows.find(row=>row.current);
  const code=String(goods.commodityCode??'');
  const meta=session.draft.fieldStates[`goods/${goods.id}/commodityCode`];const status=meta?.status;
  const suggestion=meta?.tnved&&['ambiguous','not_found','missing_name','ai_none'].includes(meta.tnved.status)&&status!=='manual'&&status!=='selected'?meta.tnved:null;
  const origin=!code?'Не заполнено':status==='manual'||status==='selected'?'Выбрано вручную':'Подобрано системой';
  const issues=[...new Set(session.validation.errors.filter(e=>e.address===item.address||e.address===`goods/${goods.id}/commodityCode`).map(e=>e.message))];
  async function choose(row:TnvedRow){setError('');try{await onChange({fieldId:'goods.commodityCode',entityId:String(goods.id),value:row.code,...(row.candidateId?{candidateId:row.candidateId}:{})});}catch(e){setError((e as Error).message);}}
  async function advise(){setError('');setAdvising(true);try{await onAdvice();}catch(e){setError((e as Error).message);}finally{setAdvising(false);}}
  const message=error||issues.join(' ');
  return <div className={`tnved-graph${message?' has-error':''}`} data-address={`goods/${goods.id}/commodityCode`}>
    <div className="locked-field-value">
      <input id={`tnved-${goods.id}`} className="graph-readonly" readOnly aria-label={`Графа 33: значение`} value={code?`${code} — ${current?.fullName??''}`.replace(/ — $/,''):''} placeholder="не заполнена" title={current?.fullName}/>
      <button type="button" className={`pencil${open?' active':''}`} disabled={busy} aria-expanded={open} aria-label="Изменить графу 33" title="Изменить" onClick={()=>setOpen(value=>!value)}>
        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M11.3 1.3a1 1 0 0 1 1.4 0l2 2a1 1 0 0 1 0 1.4l-8.5 8.5-3.4.9a.5.5 0 0 1-.6-.6l.9-3.4z" fill="currentColor"/></svg>
      </button>
    </div>
    <div className="compact-meta"><span>{origin}</span></div>
    {suggestion&&<Notification kind="warning" id={`goods-${goods.id}-tnved|${suggestion.message}`} onOpen={()=>focusElement(`tnved-${goods.id}`)}><b>Графа 33. </b>{suggestion.message}</Notification>}
    {open&&<div className="tnved-editor" role="group" aria-label="Варианты кода ТН ВЭД">
      {rows.length===0?<p className="muted">Вариантов нет: найдите код в справочнике.</p>:<table className="tnved-table">
        <thead><tr><th>Код</th><th>Полное название</th><th>Соответствие</th><th>Уверенность</th><th>Ставка</th><th>Доп. единица</th><th>Источник</th><th/></tr></thead>
        <tbody>{rows.map(row=><tr key={row.code} className={row.current?'is-current':''} aria-current={row.current||undefined}>
          <td><b>{row.code}</b></td><td>{row.fullName}</td>
          <td>{row.reason}{row.evidenceIds.length>0&&<span className="muted"> ({sourceFiles(row.evidenceIds,session.evidence).join(', ')})</span>}</td>
          <td>{row.confidence===null?'—':`${Math.round(row.confidence*100)}%`}</td><td>{row.rate??'—'}</td><td>{row.units??'нет'}</td>
          <td>{row.sourceUrl?<a href={`${row.sourceUrl}${row.page?`#page=${row.page}`:''}`} target="_blank" rel="noreferrer" aria-label={`Источник кода ${row.code}`}>↗</a>:'—'}</td>
          <td>{row.current?<span className="muted">выбран</span>:<button type="button" className="secondary" disabled={busy||!row.valid} onClick={()=>void choose(row)}>Выбрать</button>}</td>
        </tr>)}</tbody>
      </table>}
      <div className="tnved-advice"><button type="button" className="secondary" disabled={busy||advising} onClick={()=>void advise()}>{advising?'Подбираем…':'Подобрать по наименованию'}</button><span className="muted">Код подбирается по наименованию товара; код из документа учитывается как подсказка. Выбранный вручную код не меняется.</span></div>
      <TnvedSearch row={goods} busy={busy} onSelect={onChange}/>
      {/* 33.3 and other subsections of graph 33 (DT-33 §2): rarely used, so under the pencil. */}
      {extra&&<div className="compact-controls tnved-extra">{extra}</div>}
    </div>}
    <div className="compact-error" role={message?'alert':undefined}>{message&&<span>{message}</span>}</div>
  </div>;
}
