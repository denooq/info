import {useEffect,useRef,useState} from 'react';
import {domId} from './FieldRow';
import {SourcePopover} from './SourcePopover';
import {pendingInput,rememberInput,forgetInput} from './inputCache';
import {sourceFiles,sourceLabels} from './sourceLabels';
import type {CompactGraphValue,FieldChange,Graph,Registry,Session} from './types';

export function GraphTextEditor({item,graph,session,registry,busy,hint,onChange,showValidationErrors=true}:{item:CompactGraphValue;graph:Graph;session:Session;registry:Registry;busy:boolean;hint?:string;onChange:(c:FieldChange)=>Promise<void>;showValidationErrors?:boolean}) {
  const remote=item.value??'';const cached=pendingInput(session.csrfToken,item.address);const [local,setLocal]=useState(cached??remote);const localRef=useRef(cached??remote);const dirty=useRef(cached!==undefined);const [saving,setSaving]=useState(false);const [error,setError]=useState('');
  useEffect(()=>{if(!dirty.current){setLocal(remote);localRef.current=remote;}},[remote,saving]);
  function change(value:string){dirty.current=true;localRef.current=value;setLocal(value);rememberInput(session.csrfToken,item.address,value);}
  async function save(candidateId?:string,chosen?:string){
    const sent=chosen??localRef.current;setError('');setSaving(true);
    if(chosen!==undefined)change(chosen);
    try{await onChange({fieldId:'graph.text',graphId:item.graphId,entityId:item.entityId,value:sent,...(candidateId?{candidateId}:{})});if(localRef.current===sent){dirty.current=false;forgetInput(session.csrfToken,item.address);}}
    catch(e){setError((e as Error).message);}finally{setSaving(false);}
  }
  const issues=showValidationErrors?[...new Set(session.validation.errors.filter(e=>e.address===item.address).map(e=>e.message))]:[];const message=error||(showValidationErrors?(item.error||issues.join(' ')):'');
  const context={evidence:session.evidence,documents:session.documents,kindLabels:registry.catalogs.lists.documentKinds};
  const evidence=item.evidenceIds.map(id=>session.evidence[id]).filter(Boolean);
  const warningOnly=!error&&!item.error&&issues.length>0&&session.validation.errors.filter(e=>e.address===item.address).every(e=>e.severity==='warning');
  return <div className={`graph-text-editor ${message?'has-error':''}${warningOnly?' has-warning':''}`} data-address={item.address}>
    <textarea id={domId(item.address)} aria-labelledby={`graph-title-${graph.id}`} aria-invalid={!!message} value={local} disabled={busy||saving} placeholder="не удалось заполнить автоматически" onChange={e=>change(e.target.value)} onBlur={()=>{if(localRef.current!==remote||item.status==='conflict')void save();}}/>
    <div className="compact-meta"><span>{item.status==='manual'?'Введено вручную':item.status==='selected'?'Выбран источник':item.origin==='transport_document'?'По виду транспортного документа':item.origin==='profile'?'По умолчанию':remote?'Из документов':'Не заполнено'}</span>{evidence.length>0&&<SourcePopover label="Источник">{[...new Set(evidence.map(e=>e.documentName).filter(Boolean))].map(name=><span key={name}>{name}</span>)}</SourcePopover>}{hint&&<SourcePopover label="Формат">{hint}</SourcePopover>}</div>
    <div className="compact-error" role={message?'alert':undefined}>{message&&<span>{message}</span>}</div>
    <div className="compact-alternatives">{item.choices.length>1&&item.choices.map(choice=><SourcePopover key={choice.id} label={choice.evidenceIds.length===0?(choice.label??'Введено вручную'):sourceLabels(choice.evidenceIds,context)||choice.value} className={`candidate ${remote===choice.value?'selected':''}`} disabled={busy||saving} onSelect={()=>void save(choice.id,choice.value)}><span className="source-value">{choice.value}</span>{choice.evidenceIds.length===0?<span>Введено вручную</span>:sourceFiles(choice.evidenceIds,context).map(name=><span key={name}>{name}</span>)}</SourcePopover>)}</div>
  </div>;
}
