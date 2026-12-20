import React,{useEffect,useRef,useState} from 'react';
import {RepeatingGroup,ConditionalField} from './RepeatingGroup';
import {SourceButton,type SourceRow} from './Controls';
import {documentKindLabels,sourceFiles} from './sourceFiles';
import type {CompactGraphValue,Entity,FieldChange,Registry,Session} from './types';

type Vehicle={id:string;number:string;trailer:boolean};

/** «2:944AKU11/994AQQ11, KZ» → records: the first of each «/» group is the vehicle, the next ones are its trailers. */
export function parseVehicles(text:string|null|undefined):Vehicle[] {
  const body=String(text??'').replace(/^\s*\d+\s*:\s*/,'').replace(/,\s*([A-Za-z]{2}|\d{2})\s*$/,'').trim();
  if(!body||/^\d+$/.test(body))return [];
  return body.split(';').flatMap((group,g)=>group.split('/').map(part=>part.trim()).filter(Boolean).map((number,i)=>({id:`v-${g}-${i}-${number}`,number,trailer:i>0})));
}

/** Records → registration: a trailer joins the previous vehicle with «/», vehicles are separated with «;». */
export function composeVehicles(list:Vehicle[]):string {
  const groups:string[][]=[];
  for(const v of list){const number=v.number.trim();if(!number)continue;if(v.trailer&&groups.length>0)groups[groups.length-1].push(number);else groups.push([number]);}
  return groups.map(group=>group.join('/')).join(';');
}

/** Role names by the transport mode (graph 26 / 25): road has vehicle and trailer; rail, sea and air have one kind. */
function roleOf(mode:unknown):string|null {
  const code=String(mode??'');
  if(code.startsWith('2'))return 'Вагон';if(code.startsWith('1'))return 'Судно';if(code.startsWith('4'))return 'Воздушное судно';
  return null;
}

/**
 * Graphs 18/26 and 21/25 (DT-18 §8, DT-21 §8, UI-06): the graph text read-only, the vehicle records with «+» and «×»,
 * the registration country and the transport mode lookups. After a confirmed transit graph 21 is only a number.
 */
export function VehicleGraph({graphId,item,session,registry,busy,row,renderRow,onChange,onQuestion}:{graphId:'18'|'21';item:CompactGraphValue;session:Session;registry:Registry;busy:boolean;row:Entity|undefined;renderRow:(fieldId:string,row:Entity)=>React.ReactNode;onChange:(c:FieldChange)=>Promise<void>;onQuestion?:(key:string)=>void}) {
  const remote=parseVehicles(item.value);const [list,setList]=useState<Vehicle[]>(remote);const [error,setError]=useState('');const [saving,setSaving]=useState(false);
  const editing=useRef(false);const key=JSON.stringify(remote.map(v=>[v.number,v.trailer]));
  useEffect(()=>{if(!editing.current)setList(parseVehicles(item.value));},[key]);// eslint-disable-line react-hooks/exhaustive-deps
  const mode=row?.mode;const fixedRole=roleOf(mode);const border=graphId==='21';
  const short=border&&session.questions?.find(q=>q.key==='transit')?.value==='yes';
  const rail=String(mode??'').startsWith('2');
  async function save(next:Vehicle[]|string,candidateId?:string){
    setError('');setSaving(true);editing.current=false;
    try{await onChange({fieldId:'graph.text',graphId,entityId:null,value:typeof next==='string'?next:composeVehicles(next),...(candidateId?{candidateId}:{})});}
    catch(e){setError((e as Error).message);}finally{setSaving(false);}
  }
  const update=(id:string,patch:Partial<Vehicle>)=>{editing.current=true;setList(old=>old.map(v=>v.id===id?{...v,...patch}:v));};
  const sourceRows:SourceRow[]=item.choices.map(choice=>({key:choice.id,document:choice.evidenceIds.length===0?'Введено вручную':sourceFiles(choice.evidenceIds,session.evidence,documentKindLabels(session.documents,registry.catalogs.lists.documentKinds)).join(', '),value:choice.value,current:item.value===choice.value,onPick:()=>void save(choice.value,choice.id)}));
  const issues=[...new Set(session.validation.errors.filter(e=>e.address===item.address).map(e=>e.message))];const message=error||item.error||issues.join(' ');
  const modeLabel=border?'25':'26';const origin=item.mirrorOf&&item.status==='mirrored'?'Из графы 18':item.status==='manual'?'Введено вручную':item.status==='selected'?'Выбран источник':item.value?'Из документов':'Не заполнено';
  const shortCondition='После транзита указывается только количество ТС (RULE-21-01)';
  return <div className={`vehicle-graph${message?' has-error':''}`} data-address={item.address}>
    <div className="field-input"><input className="graph-readonly" readOnly aria-label={`Графа ${graphId}/${modeLabel}: значение`} value={`${item.value??'—'} · ${modeLabel} = ${String(mode??'—')}`}/><SourceButton rows={sourceRows} disabled={busy||saving}/></div>
    <div className="compact-meta"><span>{origin}</span>{short&&onQuestion&&<button type="button" className="text-button" onClick={()=>onQuestion('transit')}>Транзит: да · изменить на вкладке «Вопросы»</button>}</div>
    {short&&<label className="vehicle-count">Количество ТС<input type="number" min={0} max={999} aria-label="Количество ТС на границе" defaultValue={/^\d+$/.test(String(item.value??''))?String(item.value):''} key={String(item.value)} disabled={busy||saving} onBlur={e=>{const v=e.target.value.trim();if(v!==String(item.value??''))void save(v);}}/></label>}
    <ConditionalField available={!short} condition={shortCondition}>
      <RepeatingGroup title={border?'Активные транспортные средства':'Транспортные средства'} records={short?[]:list} busy={busy||saving}
        emptyHint={!short&&list.length===0?'Добавьте запись: нажмите «+»':undefined}
        onAdd={()=>{editing.current=true;setList(old=>[...old,{id:`new-${Date.now()}`,number:'',trailer:false}]);}}
        onRemove={record=>void save(list.filter(v=>v.id!==record.id))}
        filled={record=>record.number.trim()!==''} describe={record=>record.number||'новая запись'}>
        {record=><>
          <input className="vehicle-number" aria-label={`Номер ТС ${record.number}`.trim()} placeholder="Номер *" value={record.number} disabled={busy||saving} onChange={e=>update(record.id,{number:e.target.value})} onBlur={()=>{if(composeVehicles(list)!==composeVehicles(remote))void save(list);}}/>
          {!border&&(fixedRole?<span className="vehicle-role">{fixedRole}</span>:<select aria-label={`Роль ТС ${record.number}`.trim()} value={record.trailer?'trailer':'vehicle'} disabled={busy||saving} onChange={e=>{const next=list.map(v=>v.id===record.id?{...v,trailer:e.target.value==='trailer'}:v);setList(next);void save(next);}}><option value="vehicle">Тягач / ТС</option><option value="trailer">Прицеп, полуприцеп</option></select>)}
        </>}
      </RepeatingGroup>
    </ConditionalField>
    <div className="compact-controls vehicle-lookups">
      {row&&<ConditionalField available={!short&&!rail} condition={rail?'Для железной дороги страна не указывается (RULE-18-02)':shortCondition}>{renderRow('transport.country',row)}</ConditionalField>}
      {row&&renderRow('transport.mode',row)}
    </div>
    <div className="compact-error" role={message?'alert':undefined}>{message&&<span>{message}</span>}</div>
  </div>;
}
