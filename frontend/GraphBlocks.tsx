import {useMemo,useState} from 'react';
import {MultiSelect,type MultiOption} from './Controls';
import {useConfirm} from './Modal';
import type {CompactGraphValue,Entity,FieldChange,Session,Value} from './types';
import {FieldError,Notification} from './Notification';
import {GraphEditorContext,type GraphEditorBuffer} from './GraphEditorBuffer';
import {RepeatingGroup} from './RepeatingGroup';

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
export function GraphEditor({label,editLabel,value,busy,onSave,children}:{label:string;editLabel:string;value:string|null;busy:boolean;onSave:(changes:FieldChange[])=>Promise<void>;children:React.ReactNode}) {
  const [open,setOpen]=useState(false);const [pending,setPending]=useState<Record<string,{change:FieldChange;value:Value}>>({});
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
    <div className="locked-field-value">
      <input className="graph-readonly" readOnly aria-label={`${label}: значение`} value={value??''} placeholder="не заполнена" title={value??undefined}/>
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
export function GraphPopupEditor({item,inputs,render,busy,extra,onSave}:{item:CompactGraphValue;inputs:Input[];render:Render;busy:boolean;extra?:React.ReactNode;onSave:(changes:FieldChange[])=>Promise<void>}) {
  return <GraphEditor label={`Графа ${item.graphId}`} editLabel={`графу ${item.graphId}`} value={item.value} busy={busy} onSave={onSave}><div className="compact-controls">{inputs.map(render)}</div>{extra}</GraphEditor>;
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

/** Graph 19: 0 or 1 with its statement; inside, the container table of the shipment. */
export function ContainerGraph({item,session,lists,busy,air,onChange,onEntity}:{item:CompactGraphValue;session:Session;lists:Record<string,CatalogEntry[]>;busy:boolean;air:boolean;onChange:(c:FieldChange)=>Promise<void>;onEntity:EntityAction}) {
  const rows=(session.draft.containers??[]) as Entity[];
  const [error,setError]=useState('');
  async function save(change:FieldChange){setError('');try{await onChange(change);}catch(e){setError((e as Error).message);}}
  const select=(row:Entity,key:string,list:string,title:string)=><select aria-label={`${title} контейнера ${String(row.number??'')}`} disabled={busy} value={String(row[key]??'00')} onChange={e=>void save({fieldId:`container.${key}`,entityId:row.id,value:e.target.value})}>
    {(lists[list]??[]).map(entry=><option key={entry.code} value={entry.code}>{entry.code} · {entry.label}</option>)}
  </select>;
  return <LockedGraphField label="Графа 19" editLabel="графу 19" value={item.hint??item.value} busy={busy} openWhenEmpty={false}>
    <table className="container-table">
      <thead><tr><th>Номер контейнера</th>{!air&&<><th>Длина</th><th>Ширина и высота</th></>}<th>Тип</th><th/></tr></thead>
      <tbody>
        {rows.length===0&&<tr><td colSpan={air?3:5} className="muted">Контейнеров нет: графа 19 = 0.</td></tr>}
        {rows.map(row=><tr key={row.id}>
          <td><ContainerNumber row={row} busy={busy} onSave={value=>save({fieldId:'container.number',entityId:row.id,value})}/></td>
          {!air&&<><td>{select(row,'lengthCode','containerLengths','Длина')}</td><td>{select(row,'sizeCode','containerSizes','Ширина и высота')}</td></>}
          <td>{select(row,'typeCode','containerTypes','Тип')}</td>
          <td><button type="button" className="icon-button" disabled={busy} aria-label={`Удалить контейнер ${String(row.number??'')}`} onClick={()=>void onEntity({scope:'container',action:'remove',id:row.id})}>×</button></td>
        </tr>)}
      </tbody>
    </table>
    {air&&<p className="field-hint">Воздушный транспорт: размеры контейнера не указываются (код 00).</p>}
    <button type="button" className="secondary" disabled={busy} onClick={()=>void onEntity({scope:'container',action:'add'})}>Добавить контейнер</button>
    {error&&<Notification kind="error" id={`graph31|${error}`}>{error}</Notification>}
  </LockedGraphField>;
}

function ContainerNumber({row,busy,onSave}:{row:Entity;busy:boolean;onSave:(value:string|null)=>Promise<void>}) {
  const current=String(row.number??'');const [local,setLocal]=useState(current);
  return <input aria-label="Номер контейнера" placeholder="MSKU1234567" disabled={busy} value={local} onChange={e=>setLocal(e.target.value)} onBlur={()=>{if(local.trim()!==current)void onSave(local.trim()||null);}}/>;
}

/** Graph 31: blocks «Описание», «Упаковка», «Контейнер» one under another, each a locked field with its own fields. */
export function GoodsBlocks({item,goods,busy,issues,render,renderRow,onChange,onEntity}:{item:CompactGraphValue;goods:Entity;busy:boolean;issues:Issue[];render:Render;renderRow:(fieldId:string,row:Entity)=>React.ReactNode;onChange:(c:FieldChange)=>Promise<void>;onEntity:EntityAction}) {
  const blocks=item.blocks??[];
  return <div className="goods-blocks-31">
    {blocks.map(block=><div className={`graph-block-31 block-${block.id}`} key={block.id}>
      <span className="block-title">{block.title}</span>
      {block.id==='container'
        ?<ContainerBlock block={block} goods={goods} busy={busy} onChange={onChange}/>
        :<LockedGraphField label={`${block.title} (графа 31)`} editLabel={`блок «${block.title}»`} value={block.value} busy={busy} openWhenEmpty={block.id==='description'}>
          {block.id==='packaging'
            ?<PackagingFields block={block} goods={goods} busy={busy} issues={issues} render={render} renderRow={renderRow} onChange={onChange} onEntity={onEntity}/>
            :<div className="compact-controls">{block.inputs.map(render)}</div>}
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
