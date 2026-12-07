import {useEffect,useState} from 'react';
import {SourcePopover} from './SourcePopover';
import {domId} from './FieldRow';
import type {Entity,FieldChange,IntakeBlock,Session} from './types';

/** Graph 44 on the documents step: one row per document found in the uploaded files or attached with a chosen kind. */
export function DocumentRecords({session,busy,onChange,onRemove}:{session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;onRemove:(blockId:string)=>void}) {
  const blocks=session.intake?.blocks??[];
  if(blocks.length===0)return <p className="muted">Документы не найдены. Добавьте документ из справочника и приложите файл.</p>;
  return <div className="document-records compact-records documents-table" role="table" aria-label="Документы графы 44">
    <div className="document-record-row document-record-head" role="row"><span role="columnheader">Код</span><span role="columnheader">Наименование</span><span role="columnheader">Номер</span><span role="columnheader">Дата</span><span role="columnheader">Статус</span><span role="columnheader"><span className="visually-hidden">Удалить</span></span></div>
    {blocks.map(block=><DocumentRecordRow key={block.id} block={block} session={session} busy={busy} onChange={onChange} onRemove={onRemove}/>)}
  </div>;
}

function DocumentRecordRow({block,session,busy,onChange,onRemove}:{block:IntakeBlock;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;onRemove:(blockId:string)=>void}) {
  const record=session.draft.documents.find(row=>row.id===block.recordId)??null;
  const name=block.name??String(record?.name??'Документ');
  // Record details are validated per row: "04021: не указана дата".
  const recordErrors=record?session.validation.errors.filter(e=>e.address.startsWith(`document/${record.id}/`)):[];
  const issues=[...new Set(recordErrors.map(e=>e.message))];const warningOnly=recordErrors.length>0&&recordErrors.every(e=>e.severity==='warning');
  return <div className={`document-record document-record-row${issues.length?(warningOnly?' has-warning':' has-error'):''}`} role="row" data-document-kind={block.code} data-block={block.id}>
    <span className="document-record-code" role="cell" title={block.label}><strong>{block.code}</strong></span>
    <span className="document-record-kind" role="cell" title={block.label}>{name}</span>
    {record?<><RecordInput part="number" type="text" record={record} session={session} busy={busy} onChange={onChange}/><RecordInput part="date" type="date" record={record} session={session} busy={busy} onChange={onChange}/></>
      :<><span className="document-record-number muted" role="cell">—</span><span className="document-record-date muted" role="cell">—</span></>}
    <span className="document-record-status" role="cell">{record?'Загружен':'Будет обработан'}</span>
    <span role="cell"><button type="button" className="icon-button" disabled={busy} aria-label={`Удалить документ ${block.code} (${block.label})`} onClick={()=>onRemove(block.id)}>×</button></span>
    {issues.length>0&&<span className="document-record-errors field-error" role="alert">{issues.join('; ')}</span>}
  </div>;
}

function RecordInput({part,type,record,session,busy,onChange}:{part:'number'|'date';type:'text'|'date';record:Entity;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const value=record[part]==null?'':String(record[part]);
  const meta=session.draft.fieldStates[`document/${record.id}/${part}`];
  const isDefault=meta?.status==='default';
  const sources=(meta?.evidenceIds??[]).map(id=>session.evidence[id]).filter(Boolean);
  const [local,setLocal]=useState(value);const [error,setError]=useState('');const [saving,setSaving]=useState(false);
  useEffect(()=>{if(!saving)setLocal(value);},[value,saving]);
  const label=part==='number'?'Номер документа':'Дата документа';
  async function save(){
    if(local===value)return;
    setSaving(true);setError('');
    try{await onChange({fieldId:`document.${part}`,entityId:record.id,value:local.trim()||null,recordKind:String(record.kind),recordId:record.id});}
    catch(e){setError((e as Error).message);}
    finally{setSaving(false);}
  }
  return <span className={`document-record-${part}${isDefault?' is-default':''}`} role="cell" data-address={`document/${record.id}/${part}`}>
    <input id={domId(`document/${record.id}/${part}`)} aria-label={`${label} ${String(record.kind??'')}`} type={type} value={local} disabled={busy||saving} title={isDefault?'не найдено в документе':undefined} onChange={e=>setLocal(e.target.value)} onBlur={()=>void save()}/>
    {isDefault&&<span className="document-record-hint">не найдено в документе</span>}
    {sources.length>0&&<SourcePopover label="Источник" className="text-button field-source">{[...new Set(sources.map(e=>e.documentName).filter(Boolean))].map(name=><span key={name}>{name}</span>)}</SourcePopover>}
    {error&&<span className="field-error">{error}</span>}
  </span>;
}
