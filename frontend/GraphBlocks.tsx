import {useEffect,useMemo,useState} from 'react';
import {MultiSelect,SearchSelect,type MultiOption,type SelectOption} from './Controls';
import {useConfirm} from './Modal';
import type {CompactGraphValue,Entity,FieldChange,GraphBlockValue,Session,Value} from './types';
import {FieldError,Notification} from './Notification';
import {GraphEditorContext,useGraphEditorBuffer,type GraphEditorBuffer} from './GraphEditorBuffer';
import {ConditionalField,RepeatingGroup} from './RepeatingGroup';

type Input=CompactGraphValue['inputs'][number];
type Render=(input:Input)=>React.ReactNode;
type EntityAction=(body:Record<string,unknown>)=>Promise<void>;

/**
 * A graph or a block shown as one locked field: the composed value with a pencil inside the field.
 * The pencil opens the fields of the graph under it; an empty graph opens at once.
 */
export function LockedGraphField({label,editLabel,value,placeholder,busy,children,openWhenEmpty=true}:{label:string;editLabel:string;value:string|null;placeholder?:string;busy:boolean;children:React.ReactNode;openWhenEmpty?:boolean}) {
  const [open,setOpen]=useState(openWhenEmpty&&!value);
  return <div className="locked-field">
    <div className="locked-field-value">
      <input className="graph-readonly" readOnly aria-label={`${label}: значение`} value={value??''} placeholder={placeholder??'не заполнена'} title={value??undefined}/>
      <button type="button" className={`pencil${open?' active':''}`} disabled={busy&&!open} aria-expanded={open} aria-label={open?`Свернуть ${editLabel}`:`Изменить ${editLabel}`} title={open?'Свернуть':'Изменить'} onClick={()=>setOpen(current=>!current)}>
        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M11.3 1.3a1 1 0 0 1 1.4 0l2 2a1 1 0 0 1 0 1.4l-8.5 8.5-3.4.9a.5.5 0 0 1-.6-.6l.9-3.4z" fill="currentColor"/></svg>
      </button>
    </div>
    {open&&<div className="locked-field-panel" role="group" aria-label={label}>{children}</div>}
  </div>;
}

/**
 * GraphEditor (pencil) of a composite graph (UI-03): the row shows the graph text; the pencil opens its fields.
 * Edits are kept until «Сохранить», which sends the whole set in one request; «Отмена» drops them and nothing changes.
 */
export function GraphEditor({label,editLabel,value,busy,onSave,children,summary,aside,initialOpen=false}:{label:string;editLabel:string;value:string|null;busy:boolean;onSave:(changes:FieldChange[])=>Promise<void>;children:React.ReactNode;summary?:React.ReactNode;aside?:React.ReactNode;initialOpen?:boolean}) {
  const [open,setOpen]=useState(initialOpen);
  // A graph that needs input (a missing rate, an empty currency) opens its editor by itself.
  useEffect(()=>{if(initialOpen)setOpen(true);},[initialOpen]);const [pending,setPending]=useState<Record<string,{change:FieldChange;value:Value}>>({});
  const [error,setError]=useState('');const [saving,setSaving]=useState(false);
  const buffer=useMemo<GraphEditorBuffer>(()=>({value:address=>pending[address]?{value:pending[address].value}:undefined,put:(address,change,next)=>setPending(current=>({...current,[address]:{change,value:next}}))}),[pending]);
  const close=()=>{setPending({});setError('');setOpen(false);};
  async function save(){
    const changes=Object.values(pending).map(entry=>entry.change);
    if(changes.length===0){close();return;}
    setSaving(true);setError('');
    try{await onSave(changes);close();}catch(e){setError((e as Error).message);}finally{setSaving(false);}
  }
  return <div className="locked-field graph-editor">
    <div className={`locked-field-value${aside?' has-aside':''}`}>
      {summary?<div className="graph-readonly graph-summary" aria-label={`${label}: значение`}>{summary}</div>:<input className="graph-readonly" readOnly aria-label={`${label}: значение`} value={value??''} placeholder="не заполнена" title={value??undefined}/>}
      {aside}
      <button type="button" className={`pencil${open?' active':''}`} disabled={busy||open} aria-expanded={open} aria-label={`Изменить ${editLabel}`} title="Изменить" onClick={()=>setOpen(true)}>
        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M11.3 1.3a1 1 0 0 1 1.4 0l2 2a1 1 0 0 1 0 1.4l-8.5 8.5-3.4.9a.5.5 0 0 1-.6-.6l.9-3.4z" fill="currentColor"/></svg>
      </button>
    </div>
    {open&&<div className="locked-field-panel graph-editor-panel" role="group" aria-label={label} onKeyDown={e=>{if(e.key==='Escape'){e.stopPropagation();close();}}}>
      <GraphEditorContext.Provider value={buffer}>{children}</GraphEditorContext.Provider>
      {error&&<Notification kind="error" id={`${label}|save|${error}`}><b>{label}. </b>{error}</Notification>}
      <div className="graph-editor-actions"><button type="button" className="secondary" disabled={saving} onClick={close}>Отмена</button><button type="button" className="primary" disabled={saving||busy} onClick={()=>void save()}>Сохранить</button></div>
    </div>}
  </div>;
}

/** Graphs 20, 24, 30, 36, 37, 41: the graph text is composed from the fields of its editor. */
export function GraphPopupEditor({item,inputs,render,busy,lead,extra,onSave}:{item:CompactGraphValue;inputs:Input[];render:Render;busy:boolean;lead?:React.ReactNode;extra?:React.ReactNode;onSave:(changes:FieldChange[])=>Promise<void>}) {
  return <GraphEditor label={`Графа ${item.graphId}`} editLabel={`графу ${item.graphId}`} value={item.value} busy={busy} onSave={onSave}>{lead}<div className="compact-controls">{inputs.map(render)}</div>{extra}</GraphEditor>;
}

type CatalogEntry={code:string;label:string};
const PACKAGE_KINDS:{kind:string;title:string}[]=[
  {kind:'package',title:'Упаковка'},
  {kind:'pallet',title:'Поддон'},
  {kind:'tara',title:'Тара'},
];
/** «Вид упаковки»: «Без упаковки» excludes the kinds. */
const KIND_OPTIONS:MultiOption[]=[{value:'none',label:'Без упаковки',exclusive:true},...PACKAGE_KINDS.map(kind=>({value:kind.kind,label:kind.title}))];
type Issue={address:string;code:string;message:string};

/** Usual ISO 6346 size-type codes offered first in «Тип и размер»; any other code of the dictionary can be typed. */
const COMMON_SIZE_TYPES=['22G1','22R1','22U1','22T1','22P1','25G1','42G1','42R1','42U1','42P1','45G1','45R1','L5G1','L5R1'];
const UNKNOWN='00';

/** Value of «Тип и размер»: length, width-and-height and type codes of a container (containers_31). */
export function sizeTypeOptions(lists:Record<string,CatalogEntry[]>,air:boolean,current:{length:string;size:string;type:string}):SelectOption[] {
  const label=(list:string,code:string)=>(lists[list]??[]).find(entry=>entry.code===code)?.label;
  const option=(length:string,size:string,type:string):SelectOption|null=>{
    const typeName=label('containerTypes',type);if(!typeName)return null;
    if(length===UNKNOWN&&size===UNKNOWN)return {value:`${length}|${size}|${type}`,label:type===UNKNOWN?'Сведения отсутствуют':`${type} — ${typeName}`};
    const lengthName=label('containerLengths',length);const sizeName=label('containerSizes',size);if(!lengthName||!sizeName)return null;
    return {value:`${length}|${size}|${type}`,label:`${length}${size}${type} — ${typeName}; ${lengthName.toLocaleLowerCase('ru-RU')}; ${sizeName.toLocaleLowerCase('ru-RU')}`};
  };
  const codes:[string,string,string][]=air
    ?(lists.containerTypes??[]).map(entry=>[UNKNOWN,UNKNOWN,entry.code])
    :[[current.length,current.size,current.type],[UNKNOWN,UNKNOWN,UNKNOWN],...COMMON_SIZE_TYPES.map(code=>[code[0],code[1],code.slice(2)] as [string,string,string]),
      // The other types with the current length and size, so that a type can be found by its name.
      ...(current.length!==UNKNOWN&&current.size!==UNKNOWN?(lists.containerTypes??[]).map(entry=>[current.length,current.size,entry.code] as [string,string,string]):[])];
  const seen=new Set<string>();const result:SelectOption[]=[];
  for(const [length,size,type] of codes){const item=option(length,size,type);if(item&&!seen.has(item.value)){seen.add(item.value);result.push(item);}}
  return result;
}

/** A typed ISO code «45G1» → the three codes, when each is in the dictionary. */
export function parseSizeType(text:string,lists:Record<string,CatalogEntry[]>):string|null {
  const match=/^\s*([0-9A-Z])([0-9A-Z])([0-9A-Z]{2})\s*$/i.exec(text);if(!match)return null;
  const [length,size,type]=[match[1],match[2],match[3]].map(code=>code.toUpperCase());
  const has=(list:string,code:string)=>(lists[list]??[]).some(entry=>entry.code===code);
  return has('containerLengths',length)&&has('containerSizes',size)&&has('containerTypes',type)?`${length}|${size}|${type}`:null;
}

/**
 * Graph 19 (DT-19 §8, UI-05 with UI-06 records): the flag 0/1 read-only from the answer about the container with a link
 * to «Опросник»; the group «Контейнеры» — number and «Тип и размер» per record — is grey and empty unless the answer is «Да».
 * Which container belongs to which goods is set in graph 31.
 */
export function ContainerGraph({item,session,lists,busy,air,onChanges,onEntity,onQuestion}:{item:CompactGraphValue;session:Session;lists:Record<string,CatalogEntry[]>;busy:boolean;air:boolean;onChanges:(c:FieldChange[])=>Promise<void>;onEntity:EntityAction;onQuestion:(key:string)=>void}) {
  const question=session.questions?.find(q=>q.key==='container');const inContainer=question?.value==='yes';
  const rows=inContainer?(session.draft.containers??[]) as Entity[]:[];
  const [error,setError]=useState('');
  async function save(changes:FieldChange[]){setError('');try{await onChanges(changes);}catch(e){setError((e as Error).message);}}
  const captions:Record<string,string>={document:'Из документов',user:'Введено вручную',default:'По умолчанию'};
  const issues=session.validation.errors.filter(e=>e.graphId==='19').map(e=>e.message);const message=error||[...new Set(issues)].join(' ');
  return <div className={`container-graph${message?' has-error':''}`}>
    <input className="graph-readonly" readOnly aria-label="Графа 19: значение" value={item.hint??item.value??''}/>
    <div className="compact-meta"><span>{question?.source&&question.value?captions[question.source]:'Нет ответа'}</span><button type="button" className="text-button" onClick={()=>onQuestion('container')}>Изменить на вкладке «Опросник»</button></div>
    <ConditionalField available={inContainer} condition="Доступно, если на вопрос о контейнере ответ «Да»">
      <RepeatingGroup title="Контейнеры" records={rows} busy={busy} invalid={!!message&&inContainer} emptyHint={inContainer&&rows.length===0?'Добавьте контейнер: нажмите «+»':undefined}
        onAdd={()=>void onEntity({scope:'container',action:'add'})} onRemove={row=>void onEntity({scope:'container',action:'remove',id:row.id})}
        filled={row=>String(row.number??'').trim()!==''} describe={row=>`контейнер ${String(row.number??'')}`.trim()}>
        {row=>{
          const current={length:String(row.lengthCode??UNKNOWN),size:String(row.sizeCode??UNKNOWN),type:String(row.typeCode??UNKNOWN)};
          return <>
            <ContainerNumber row={row} busy={busy} onSave={value=>save([{fieldId:'container.number',entityId:row.id,value}])}/>
            <SearchSelect id={`container-size-type-${row.id}`} value={`${current.length}|${current.size}|${current.type}`} options={sizeTypeOptions(lists,air,current)} disabled={busy} allowText placeholder="Тип и размер"
              onSelect={value=>{const code=value.includes('|')?value:parseSizeType(value,lists);if(!code){setError('Тип и размер: введите код вида 45G1 из справочника.');return;}
                const [lengthCode,sizeCode,typeCode]=code.split('|');void save([{fieldId:'container.lengthCode',entityId:row.id,value:lengthCode},{fieldId:'container.sizeCode',entityId:row.id,value:sizeCode},{fieldId:'container.typeCode',entityId:row.id,value:typeCode}]);}}/>
          </>;
        }}
      </RepeatingGroup>
    </ConditionalField>
    {air&&inContainer&&<p className="field-hint">Воздушный транспорт: размеры контейнера не указываются (код 00).</p>}
    <div className="compact-error" role={message?'alert':undefined}>{message&&<span>{message}</span>}</div>
  </div>;
}

function ContainerNumber({row,busy,onSave}:{row:Entity;busy:boolean;onSave:(value:string|null)=>Promise<void>}) {
  const current=String(row.number??'');const [local,setLocal]=useState(current);
  return <input className="container-number" aria-label="Номер контейнера" placeholder="Номер контейнера *" disabled={busy} value={local} onChange={e=>setLocal(e.target.value)} onBlur={()=>{if(local.trim()!==current)void onSave(local.trim()||null);}}/>;
}

/** Graph 31: blocks «Описание», «Упаковка», «Контейнер» one under another, each a locked field with its own fields. */
export function GoodsBlocks({item,goods,busy,issues,render,renderRow,renderMarks,onChange,onEntity}:{item:CompactGraphValue;goods:Entity;busy:boolean;issues:Issue[];render:Render;renderRow:(fieldId:string,row:Entity)=>React.ReactNode;renderMarks?:(block:GraphBlockValue)=>React.ReactNode;onChange:(c:FieldChange)=>Promise<void>;onEntity:EntityAction}) {
  // Block «Марки и маркировка» is a part of «Описание»: its questions (default «Нет») and the fields they open are under the same pencil.
  const marks=renderMarks?(item.blocks??[]).find(block=>block.id==='marks'):undefined;
  const blocks=(item.blocks??[]).filter(block=>block!==marks);
  return <div className="goods-blocks-31">
    {blocks.map(block=><div className={`graph-block-31 block-${block.id}`} key={block.id}>
      <span className="block-title">{block.title}</span>
      {block.id==='container'
        ?<ContainerBlock block={block} goods={goods} busy={busy} onChange={onChange}/>
        :<LockedGraphField label={`${block.title} (графа 31)`} editLabel={`блок «${block.title}»`} value={block.id==='description'&&marks?.value?[block.value,marks.value].filter(Boolean).join(' '):block.value} busy={busy} openWhenEmpty={block.id==='description'}>
          {block.id==='packaging'
            ?<PackagingFields block={block} goods={goods} busy={busy} issues={issues} render={render} renderRow={renderRow} onChange={onChange} onEntity={onEntity}/>
            :<div className="compact-controls">{block.inputs.map(render)}</div>}
          {block.id==='description'&&marks&&renderMarks?.(marks)}
        </LockedGraphField>}
    </div>)}
    {blocks.length===0&&<p className="muted">Нет блоков графы 31. Проверьте, что frontend и backend обновлены вместе.</p>}
  </div>;
}

/**
 * Block 2: «Количество мест», «Вид упаковки» (a list with ticks) and a section with «+» for each ticked kind.
 * Unticking a kind that has rows asks first: its rows are deleted with it.
 */
function PackagingFields({block,goods,busy,issues,render,renderRow,onChange,onEntity}:{block:NonNullable<CompactGraphValue['blocks']>[number];goods:Entity;busy:boolean;issues:Issue[];render:Render;renderRow:(fieldId:string,row:Entity)=>React.ReactNode;onChange:(c:FieldChange)=>Promise<void>;onEntity:EntityAction}) {
  const [error,setError]=useState('');const [modal,confirm]=useConfirm();
  const rows=(block.packages??[]) as Entity[];
  const kindsInput=block.inputs.find(input=>input.fieldId==='goods.packageKinds');
  const kinds=Array.isArray(kindsInput?.value)?kindsInput.value as string[]:[];
  const values=goods.noPackage===true?['none']:kinds;
  const address=`goods/${goods.id}/packageKinds`;const id=`packaging-kinds-${goods.id}`;
  const own=issues.filter(issue=>issue.address===address);
  const required=own.filter(issue=>issue.code==='PACKAGE_KIND_REQUIRED');
  async function choose(next:string[]){
    const removed=PACKAGE_KINDS.filter(kind=>!next.includes(kind.kind)).flatMap(kind=>rows.filter(row=>row.kind===kind.kind).map(row=>`${kind.title}: ${String(row.code??'без кода')}${row.quantity!=null?` — ${String(row.quantity)}`:''}`));
    if(removed.length>0&&!await confirm({title:'Удалить строки упаковки?',body:<><p>Снятый вид упаковки удалит строки:</p><ul>{removed.map(line=><li key={line}>{line}</li>)}</ul></>,confirm:'Удалить',danger:true}))return;
    setError('');try{await onChange({fieldId:'goods.packageKinds',entityId:goods.id,value:next});}catch(e){setError((e as Error).message);}
  }
  return <div className="packaging-fields">{modal}
    <div className="compact-controls">{block.inputs.filter(input=>input.fieldId!=='goods.packageKinds').map(render)}</div>
    <div className={`field-row${required.length>0||error?' has-error':''}`} data-address={address}>
      <label className="field-label" htmlFor={id}>Вид упаковки<span className="required" aria-label="обязательное поле"> *</span><span className="field-location">ДТ 31</span></label>
      <div className="field-control">
        <div className="field-input"><MultiSelect id={id} label="Вид упаковки" values={values} options={KIND_OPTIONS} disabled={busy} invalid={required.length>0||!!error} describedBy={required.length>0||error?`${id}-error`:undefined} placeholder="Выберите вид упаковки" onChange={next=>void choose(next)}/></div>
        {error?<FieldError fieldId={id} label="Вид упаковки" message={error}/>:required.length>0&&<span className="visually-hidden" id={`${id}-error`}>{required[0].message}</span>}
      </div>
    </div>
    {PACKAGE_KINDS.filter(kind=>values.includes(kind.kind)).map(kind=>{
      const list=rows.filter(row=>row.kind===kind.kind);
      const empty=own.some(issue=>issue.code==='PACKAGE_KIND_EMPTY'&&issue.message.startsWith(`«${kind.title}»`));
      return <RepeatingGroup key={kind.kind} title={kind.title} records={list} busy={busy} invalid={empty} emptyHint={empty?'Добавьте упаковку: нажмите «+» или снимите отметку.':undefined}
        onAdd={()=>void onEntity({scope:'package',action:'add',goodsId:goods.id,kind:kind.kind})} onRemove={row=>void onEntity({scope:'package',action:'remove',id:row.id})}
        filled={row=>row.code!=null||row.quantity!=null} describe={row=>`${kind.title} ${String(row.code??'')}`.trim()}>
        {row=><>{renderRow('package.code',row)}{renderRow('package.quantity',row)}</>}
      </RepeatingGroup>;
    })}
  </div>;
}

/** Block 3: containers of graph 19 with a tick each and the load «1 — весь», «2 — часть»; graph 19 = 0 is only a statement. */
function ContainerBlock({block,goods,busy,onChange}:{block:NonNullable<CompactGraphValue['blocks']>[number];goods:Entity;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const [error,setError]=useState('');
  if(block.containerFlag!=='1')return <input className="graph-readonly" readOnly aria-label="Контейнер (графа 31): значение" value={block.value??''}/>;
  const chosen=block.selected??[];const loads=block.loads??{};
  async function save(change:FieldChange){setError('');try{await onChange(change);}catch(e){setError((e as Error).message);}}
  const numbers=(block.containers??[]).map(row=>String(row.number??'')).filter(Boolean);
  async function toggle(number:string){
    const next=chosen.includes(number)?chosen.filter(n=>n!==number):[...chosen,number];
    await save({fieldId:'goods.containerNumbers',entityId:goods.id,value:next});
  }
  const load=(number:string,code:string)=>void save({fieldId:'goods.containerLoads',entityId:goods.id,value:chosen.map(n=>`${n}:${n===number?code:(loads[n]??'1')}`)});
  return <LockedGraphField label="Контейнер (графа 31)" editLabel="блок «Контейнер»" value={block.value} busy={busy} openWhenEmpty>
    <fieldset className={`container-picker${chosen.length===0?' needs-review':''}`} data-address={`goods/${goods.id}/containerNumbers`}><legend>Контейнеры графы 19</legend>
      {numbers.map(number=><span className="container-choice" key={number}>
        <label><input type="checkbox" checked={chosen.includes(number)} disabled={busy} onChange={()=>void toggle(number)}/>{number}</label>
        {chosen.includes(number)&&<select aria-label={`Загрузка контейнера ${number}`} disabled={busy} value={loads[number]??'1'} onChange={e=>load(number,e.target.value)}><option value="1">1 — товар занимает весь контейнер</option><option value="2">2 — часть контейнера</option></select>}
      </span>)}
      {chosen.length===0&&<span className="field-hint">Отметьте контейнер товара</span>}
    </fieldset>
    {error&&<Notification kind="error" id={`graph31|${error}`}>{error}</Notification>}
  </LockedGraphField>;
}

/** Kinds of goods location with a register (DT-30 §8): the certificate number is required. */
const LOCATION_REGISTERED=['11','21','22','25','31','41','60','61','62','80'];
/** Which requisite of graph 30 a kind of place allows; the condition is the Tooltip of a grey field. */
function locationAvailability(fieldId:string,code:string):{available:boolean;condition:string} {
  if(fieldId==='declaration.locationRegistration')return {available:LOCATION_REGISTERED.includes(code)||code==='99',condition:'Доступно для мест с реестром (11, 21, 22, 25, 31, 41, 60, 61, 62, 80) и для 99'};
  if(fieldId==='declaration.locationAddress')return {available:code==='99',condition:'Доступно для вида места 99'};
  if(fieldId==='declaration.locationTransportMode'||fieldId==='declaration.locationVehicles')return {available:code==='52',condition:'Доступно для вида места 52 «Транспортное средство»'};
  return {available:true,condition:''};
}

/**
 * Graph 30 (DT-30 §8, UI-04): the card of requisites behind the pencil. Fields the chosen kind of place does not use
 * are grey with the condition in a Tooltip; the kind is read from the unsaved edit, so the card follows at once.
 */
export function LocationInput({input,savedCode,render}:{input:Input;savedCode:string;render:Render}) {
  const buffer=useGraphEditorBuffer();const pending=buffer?.value('declaration/_/locationCode');
  const code=String(pending?pending.value??'':savedCode);
  const {available,condition}=locationAvailability(input.fieldId,code);
  return <ConditionalField key={input.address} available={available} condition={condition}>{render(input)}</ConditionalField>;
}

/** Subfields of block «Марки и маркировка» opened by each goods question (DT-31 §2, DT-Facts §6). */
export const MARK_FACTS:{fact:string;fields:string[];condition:string}[]=[
  {fact:'exciseStamps',fields:['goods.exciseStamps'],condition:'Доступно, если товар маркируется акцизными марками'},
  {fact:'marking',fields:['goods.markingCodes'],condition:'Доступно, если товар подлежит маркировке'},
  {fact:'traceable',fields:['goods.traceQuantity','goods.traceUnit'],condition:'Доступно, если товар подлежит прослеживаемости'},
];
