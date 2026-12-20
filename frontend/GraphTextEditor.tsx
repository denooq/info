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
      ?<OfficePoints id={domId(item.address)} value={local} options={suggestions} invalid={!!message} disabled={busy||saving} onSave={value=>void save(undefined,value)}/>
      :<AutoTextarea id={domId(item.address)} multiline aria-labelledby={titleId??`graph-title-${graph.id}`} aria-invalid={!!message} value={local} disabled={busy||saving} placeholder="не удалось заполнить автоматически" onChange={e=>change(e.target.value)} onBlur={()=>{if(localRef.current!==remote||item.status==='conflict')void save();}}/>}
      <SourceButton rows={sourceRows} disabled={busy||saving}/></div>
    <div className="compact-meta"><span>{item.mirrorOf&&item.status==='mirrored'?`Как в графе ${item.mirrorOf}`:item.status==='manual'?'Введено вручную':item.status==='selected'?'Выбран источник':item.origin==='transport_document'?'По виду транспортного документа':item.origin==='profile'?'По умолчанию':remote?'Из документов':'Не заполнено'}</span>{hint&&<SourcePopover label="Формат">{hint}</SourcePopover>}</div>
    <div className="compact-error" role={message?'alert':undefined}>{message&&<span>{message}</span>}</div>
  </div>;
}

/**
 * Graph 29 (DT-29 §8, UI-02): one customs office lookup per crossing point; «+ Добавить пункт» adds the next point,
 * «×» removes it. The graph text keeps one point per line.
 */
function OfficePoints({id,value,options,invalid,disabled,onSave}:{id:string;value:string;options:SelectOption[];invalid:boolean;disabled:boolean;onSave:(value:string)=>void}) {
  const saved=value.split('\n').map(line=>line.trim()).filter(Boolean);const [blank,setBlank]=useState(false);
  const points=saved.length===0||blank?[...saved,'']:saved;
  const store=(list:string[])=>{setBlank(false);onSave(list.filter(Boolean).join('\n'));};
  return <div className="office-points">{points.map((point,index)=><div className="office-point" key={`${index}-${point}`}>
    <SearchSelect id={index===0?id:`${id}-${index+1}`} value={point} options={options} invalid={invalid&&index===0} disabled={disabled} placeholder="Код или название таможенного органа" onSelect={chosen=>store(points.map((old,i)=>i===index?chosen:old))}/>
    {index>0&&<button type="button" className="icon-button" aria-label={`Удалить пункт ${index+1}`} disabled={disabled} onClick={()=>store(points.filter((_,i)=>i!==index))}>×</button>}
  </div>)}
    {!blank&&saved.length>0&&<button type="button" className="text-button add-point" disabled={disabled} onClick={()=>setBlank(true)}>+ Добавить пункт</button>}
  </div>;
}
