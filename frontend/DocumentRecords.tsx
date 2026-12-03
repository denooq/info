import {useEffect,useState} from 'react';
import {SourcePopover} from './SourcePopover';
import type {Entity,FieldChange,Registry,Session} from './types';

type Row={record:Entity;fileId:string|null;placeholder:boolean};

/** Graph 44: one compact line per attached document — "code (description) | number | date". */
export function DocumentRecords({session,registry,busy,goodsId,onChange}:{session:Session;registry:Registry;busy:boolean;goodsId:string|null;onChange:(c:FieldChange)=>Promise<void>;onEntity:(b:Record<string,unknown>)=>Promise<void>}) {
  const files=session.documents.filter(file=>file.groupId&&session.uploadGroups?.some(group=>group.id===file.groupId));
  const records=session.draft.documents.filter(record=>{const ids=Array.isArray(record.goodsIds)?record.goodsIds as string[]:[];return ids.length===0||(goodsId!==null&&ids.includes(goodsId));});
  const linked=new Set(records.flatMap(record=>(record.documentIds as string[]|undefined)??[]));
  const rows:Row[]=records.map(record=>({record,fileId:null,placeholder:false}));
  for(const file of files)if(!linked.has(file.id)) {
    const group=session.uploadGroups?.find(item=>item.id===file.groupId);if(!group)continue;
    const name=registry.catalogs.lists.documentKinds.find(item=>item.code===group.code)?.label??group.name;
    rows.push({record:{id:`unmapped-${file.id}`,kind:group.code,name,number:null,date:null,documentIds:[file.id]},fileId:file.id,placeholder:true});
  }
  if(rows.length===0)return <p className="muted">Прикреплённые документы не распознаны как записи графы 44.</p>;
  return <div className="document-records compact-records" role="table" aria-label="Документы графы 44">
    {rows.map(row=><DocumentRecordRow key={row.record.id} row={row} session={session} busy={busy} onChange={onChange}/>)}
  </div>;
}

function DocumentRecordRow({row,session,busy,onChange}:{row:Row;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const {record,fileId,placeholder}=row;
  const kind=String(record.kind??'');const name=String(record.name??'Документ');
  const fileNames=session.documents.filter(file=>((record.documentIds as string[]|undefined)??[]).includes(file.id)).map(file=>file.name).join(', ');
  return <div className="document-record document-record-row" role="row" data-document-kind={kind}>
    <span className="document-record-kind" role="cell" title={`${kind} — ${name}${fileNames?`\n${fileNames}`:''}`}><strong>{kind}</strong> ({name})</span>
    <RecordInput part="number" type="text" record={record} fileId={fileId} placeholder={placeholder} session={session} busy={busy} onChange={onChange}/>
    <RecordInput part="date" type="date" record={record} fileId={fileId} placeholder={placeholder} session={session} busy={busy} onChange={onChange}/>
  </div>;
}

function RecordInput({part,type,record,fileId,placeholder,session,busy,onChange}:{part:'number'|'date';type:'text'|'date';record:Entity;fileId:string|null;placeholder:boolean;session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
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
    try{await onChange({fieldId:`document.${part}`,entityId:placeholder?null:record.id,value:local.trim()||null,recordKind:String(record.kind),...(placeholder?{recordFileId:fileId??undefined}:{recordId:record.id})});}
    catch(e){setError((e as Error).message);}
    finally{setSaving(false);}
  }
  return <span className={`document-record-${part}${isDefault?' is-default':''}`} role="cell" data-address={`document/${record.id}/${part}`}>
    <input aria-label={`${label} ${String(record.kind??'')}`} type={type} value={local} disabled={busy||saving} title={isDefault?'не найдено в документе':undefined} onChange={e=>setLocal(e.target.value)} onBlur={()=>void save()}/>
    {isDefault&&<span className="document-record-hint">не найдено в документе</span>}
    {sources.length>0&&<SourcePopover label="Источник" className="text-button field-source">{sources.map((source,index)=><span key={index}>{source.documentName}{source.page?`, стр. ${source.page}`:''}<br/>{source.quote}</span>)}</SourcePopover>}
    {error&&<span className="field-error">{error}</span>}
  </span>;
}
