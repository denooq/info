import {useEffect,useRef,useState} from 'react';
import type {DocumentKind} from './DocumentKindSelector';
import {ACCEPT} from './uploads';
import {domId} from './FieldRow';
import type {Entity,FieldChange,IntakeBlock,Session} from './types';
import {Notification,focusElement} from './Notification';

export type PendingRow={key:string;kind:DocumentKind};

/** Sheet icon in front of a document kind; its colour follows the row state. */
function KindIcon() {
  return <svg className="document-kind-icon" viewBox="0 0 16 16" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M4 1.5h5.5L13 5v9.5H4z"/><path d="M9.5 1.5V5H13"/></svg>;
}
type Upload=Session['documents'][number];
type Props={session:Session;busy:boolean;pending?:PendingRow[];waiting?:Upload[];onChange:(c:FieldChange)=>Promise<void>;onRemove:(blockId:string)=>void;onRemoveFile?:(id:string)=>void;onAttach?:(row:PendingRow,file:File)=>void;onDiscard?:(row:PendingRow)=>void};

/**
 * Graph 44 on the documents tab: "Вид документа | Номер | Дата | ×". Documents added from the classifier come first
 * and wait for their file; files uploaded after the first run wait for "Распознать" to be split into documents.
 */
export function DocumentRecords({session,busy,pending=[],waiting=[],onChange,onRemove,onRemoveFile,onAttach,onDiscard}:Props) {
  const blocks=session.intake?.blocks??[];
  return <div className="document-records compact-records documents-table" role="table" aria-label="Документы">
    <div className="document-record-row document-record-head" role="row"><span role="columnheader">Вид документа</span><span role="columnheader">Номер</span><span role="columnheader">Дата</span><span role="columnheader"><span className="visually-hidden">Удалить</span></span></div>
    {pending.map(row=><PendingRecordRow key={row.key} row={row} busy={busy} onAttach={file=>onAttach?.(row,file)} onDiscard={()=>onDiscard?.(row)}/>)}
    {waiting.map(file=><div key={file.id} className="document-record document-record-row is-waiting" role="row" data-file={file.id}>
      <span className="document-record-kind" role="cell" title={file.name}><KindIcon/><span>{file.name}</span></span>
      <span className="document-record-wait muted" role="cell">Вид определится при распознавании</span>
      <span role="cell"><button type="button" className="icon-button" disabled={busy} aria-label={`Удалить файл ${file.name}`} onClick={()=>onRemoveFile?.(file.id)}>×</button></span>
    </div>)}
    {blocks.map(block=><DocumentRecordRow key={block.id} block={block} session={session} busy={busy} onChange={onChange} onRemove={onRemove}/>)}
  </div>;
}

function PendingRecordRow({row,busy,onAttach,onDiscard}:{row:PendingRow;busy:boolean;onAttach:(file:File)=>void;onDiscard:()=>void}) {
  const input=useRef<HTMLInputElement>(null);
  return <div className="document-record document-record-row is-pending" role="row" data-document-kind={row.kind.code} data-pending="true">
    <span className="document-record-kind" role="cell" title={row.kind.name}><KindIcon/><span><strong>{row.kind.code}</strong> · {row.kind.name}</span></span>
    <span className="document-record-attach" role="cell"><button type="button" className="secondary" disabled={busy} onClick={()=>input.current?.click()}>Прикрепите документ</button>
      <input className="visually-hidden" ref={input} aria-label={`Файл документа ${row.kind.code}`} type="file" accept={ACCEPT} disabled={busy} onChange={e=>{const file=e.currentTarget.files?.[0];e.currentTarget.value='';if(file)onAttach(file);}}/></span>
    <span role="cell"><button type="button" className="icon-button" disabled={busy} aria-label={`Удалить строку ${row.kind.code}`} onClick={onDiscard}>×</button></span>
    <span className="document-record-errors document-record-hint" role="note">Прикрепите документ или удалите строку</span>
  </div>;
}

function DocumentRecordRow({block,session,busy,onChange,onRemove}:{block:IntakeBlock;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;onRemove:(blockId:string)=>void}) {
  const record=session.draft.documents.find(row=>row.id===block.recordId)??null;
  const name=block.name??String(record?.name??'Документ');
  // Record details are validated per row: "04021: не указана дата".
  const recordErrors=record?session.validation.errors.filter(e=>e.address.startsWith(`document/${record.id}/`)):[];
  const issues=[...new Set(recordErrors.map(e=>e.message))];const warningOnly=recordErrors.length>0&&recordErrors.every(e=>e.severity==='warning');
  return <div className={`document-record document-record-row${issues.length?(warningOnly?' has-warning':' has-error'):''}`} role="row" data-document-kind={block.code} data-block={block.id}>
    <span className="document-record-kind" role="cell" title={block.label}><KindIcon/><span><strong>{block.code}</strong> · {name}</span></span>
    {record?<><RecordInput part="number" type="text" record={record} session={session} busy={busy} onChange={onChange}/><RecordInput part="date" type="date" record={record} session={session} busy={busy} onChange={onChange}/></>
      :<span className="document-record-wait muted" role="cell">Номер и дата появятся после распознавания</span>}
    <span role="cell"><button type="button" className="icon-button" disabled={busy} aria-label={`Удалить документ ${block.code} (${block.label})`} onClick={()=>onRemove(block.id)}>×</button></span>
    {issues.length>0&&<Notification kind={warningOnly?'warning':'error'} id={`record-${block.id}|${issues.join('; ')}`} code={recordErrors[0]?.code} onOpen={()=>focusElement(record?domId(`document/${record.id}/number`):'')}><b>{block.code} · {name}. </b>{issues.join('; ')}</Notification>}
  </div>;
}

function RecordInput({part,type,record,session,busy,onChange}:{part:'number'|'date';type:'text'|'date';record:Entity;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const value=record[part]==null?'':String(record[part]);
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
  // A number or date missing in the document is simply "н/д" or today's date: no source link and no "not found" mark.
  return <span className={`document-record-${part}`} role="cell" data-address={`document/${record.id}/${part}`}>
    <input id={domId(`document/${record.id}/${part}`)} aria-label={`${label} ${String(record.kind??'')}`} type={type} value={local} disabled={busy||saving} onChange={e=>setLocal(e.target.value)} onBlur={()=>void save()}/>
    {error&&<Notification kind="error" id={`record-${record.id}-${part}|${error}`} onOpen={()=>focusElement(domId(`document/${record.id}/${part}`))}><b>{label}. </b>{error}</Notification>}
  </span>;
}
