import {useEffect,useRef,useState} from 'react';
import {domId} from './FieldRow';
import {SourcePopover} from './SourcePopover';
import {AutoTextarea,SearchSelect,SourceButton,type SelectOption,type SourceRow} from './Controls';
import {pendingInput,rememberInput,forgetInput} from './inputCache';
import {documentKindLabels,sourceFiles} from './sourceFiles';
import type {CompactGraphValue,FieldChange,Graph,Registry,Session} from './types';

export function GraphTextEditor({item,graph,session,registry,busy,hint,onChange,showValidationErrors=true,titleId,suggestions}:{item:CompactGraphValue;graph:Graph;session:Session;registry?:Registry;busy:boolean;hint?:string;onChange:(c:FieldChange)=>Promise<void>;showValidationErrors?:boolean;titleId?:string;suggestions?:SelectOption[]}) {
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
  const evidence=item.evidenceIds.map(id=>session.evidence[id]).filter(Boolean);
  const sourceRows:SourceRow[]=item.choices.length>0
    ?item.choices.map(choice=>({key:choice.id,document:choice.evidenceIds.length===0?'Введено вручную':sourceFiles(choice.evidenceIds,session.evidence,documentKindLabels(session.documents,registry?.catalogs.lists.documentKinds)).join(', '),value:choice.value,current:remote===choice.value,onPick:()=>void save(choice.id,choice.value)}))
    :evidence.length>0?[{key:'current',document:[...new Set(evidence.map(e=>`${e.documentName}${e.page?`, стр. ${e.page}`:''}`))].join(', '),value:remote,current:remote!=='' }]:[];
  const conflict=item.status==='conflict';
  const warningOnly=!error&&!item.error&&issues.length>0&&session.validation.errors.filter(e=>e.address===item.address).every(e=>e.severity==='warning');
  return <div className={`graph-text-editor ${message?'has-error':''}${warningOnly?' has-warning':''}${conflict?' has-conflict':''}`} data-address={item.address}>
    <div className="field-input">{suggestions
      ?<SearchSelect id={domId(item.address)} value={local} options={suggestions} allowText invalid={!!message} disabled={busy||saving} placeholder="Код и наименование таможенного органа" onSelect={value=>void save(undefined,value)}/>
      :<AutoTextarea id={domId(item.address)} multiline aria-labelledby={titleId??`graph-title-${graph.id}`} aria-invalid={!!message} value={local} disabled={busy||saving} placeholder="не удалось заполнить автоматически" onChange={e=>change(e.target.value)} onBlur={()=>{if(localRef.current!==remote||item.status==='conflict')void save();}}/>}
      <SourceButton rows={sourceRows} disabled={busy||saving}/></div>
    <div className="compact-meta"><span>{item.mirrorOf&&item.status==='mirrored'?`Как в графе ${item.mirrorOf}`:item.status==='manual'?'Введено вручную':item.status==='selected'?'Выбран источник':item.origin==='transport_document'?'По виду транспортного документа':item.origin==='profile'?'По умолчанию':remote?'Из документов':'Не заполнено'}</span>{hint&&<SourcePopover label="Формат">{hint}</SourcePopover>}</div>
    <div className="compact-error" role={message?'alert':undefined}>{message&&<span>{message}</span>}</div>
  </div>;
}
