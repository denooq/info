import { useEffect, useRef, useState, type ReactNode } from 'react';
import type { Field, FieldChange, Registry, Session, Value } from './types';
import {AutoTextarea,SearchSelect,SourceButton,type SourceRow} from './Controls';
import {pendingInput,rememberInput,forgetInput} from './inputCache';
import {documentKindLabels,sourceFiles,sourceLinks} from './sourceFiles';
import {FieldError,Notification,focusElement} from './Notification';
import {useGraphEditorBuffer} from './GraphEditorBuffer';

export function required(condition: Field['requiredWhen'], row: Record<string, unknown>): boolean {
  if (typeof condition === 'boolean') return condition;
  if (condition.op === 'eq') return (row[condition.field!] ?? null) === condition.value;
  if (condition.op === 'all') return condition.args!.every(c => required(c, row));
  if (condition.op === 'any') return condition.args!.some(c => required(c, row));
  if (condition.op === 'not') return !required(condition.arg!, row);
  return false;
}
export const addressOf = (field: Field, id: string | null) => `${field.scope}/${id ?? '_'}/${field.key}`;
export const domId = (address: string) => `field-${address.replaceAll('/', '-')}`;
const display = (value: Value) => Array.isArray(value) ? value.join('; ') : value === null ? '' : String(value);
const roles: Record<string,string> = { seller:'Продавец',buyer:'Покупатель',consignor:'Отправитель',consignee:'Получатель',declarant:'Декларант',financial:'Лицо, ответственное за финансовое урегулирование',arrival:'При прибытии',border:'На границе' };
export { roles };

export function FieldRow({ field, row, entityId, session, registry, busy, onChange, referenceAction, showValidationErrors=true }: { field: Field; row: Record<string, unknown>; entityId: string | null; session: Session; registry: Registry; busy: boolean; onChange: (change: FieldChange) => Promise<void>; referenceAction?:ReactNode; showValidationErrors?:boolean }) {
  const buffer = useGraphEditorBuffer();
  const address = addressOf(field, entityId); const meta = session.draft.fieldStates[address];
  const buffered = buffer?.value(address);
  const value = (buffered ? buffered.value : row[field.key] ?? null) as Value;
  const renderedValue=display(value);
  const cached=pendingInput(session.csrfToken,address);
  const [local, setLocal] = useState(cached??renderedValue); const [error, setError] = useState(''); const [saving,setSaving]=useState(false);
  const dirty=useRef(cached!==undefined);const localRef=useRef(cached??renderedValue);
  useEffect(() => { if(!dirty.current){setLocal(renderedValue);localRef.current=renderedValue;setError('');} }, [renderedValue,saving]);
  const active = required(field.requiredWhen, row);
  const candidates = Object.values(session.candidates).filter(c => c.address === address);
  const choices = candidates.filter(c => c.valid).sort((a,b)=>(a.rank??99)-(b.rank??99));
  const manualChoice='manual-current';
  // A hand-typed value is listed only next to document values to return to; alone it needs no source button.
  if(meta?.status==='manual'&&value!==null&&choices.length>0&&!choices.some(c=>JSON.stringify(c.value)===JSON.stringify(value)))choices.push({id:manualChoice,address,fieldId:field.id,entityId,value,unit:field.unit??null,valid:true,issues:[],evidenceIds:meta?.evidenceIds??[]});
  const sourceIds = meta?.evidenceIds?.length ? meta.evidenceIds : candidates.length === 1 ? candidates[0].evidenceIds ?? [] : [];
  const sources = sourceIds.map(id => session.evidence[id]).filter(Boolean);
  const empty = renderedValue === '';
  // Variants of a filled field stay in the source window; only an empty field is highlighted.
  const conflict = empty && !!(meta?.conflict || meta?.needsReview);
  // Rejected AI candidates of an empty, untouched field: shown with their quote and offered as a manual value.
  const rejected = empty && choices.length === 0 && !['manual','selected'].includes(meta?.status ?? '') && !meta?.evidenceIds?.length ? candidates.filter(c => !c.valid) : [];
  const warnings = rejected.length > 0 ? [...new Set(rejected.flatMap(c => c.issues))] : [];
  const errors = showValidationErrors ? session.validation.errors.filter(e => e.address === address) : [];
  const fixed = field.acquisition.includes('calculated') || Object.hasOwn(field, 'fixedValue') || (field.scope === 'party' && field.key === 'role') || (field.scope === 'transport' && field.key === 'stage') || field.id === 'document.dateRequired' || (field.id==='document.kind' && (row._requiredPlaceholder===true||row._recordPlaceholder===true)) || (session.capabilities?.nbkRates===true && ['declaration.calculationDate','rate.date'].includes(field.id)) || (field.scope==='goods' && !!row._tariff && (['additionalUnitRequired','additionalUnit','secondaryAdditionalUnitRequired','secondaryAdditionalUnit'].includes(field.key) || field.key==='dutyQuantity' && meta?.status==='linked'));
  async function save(next: Value) {
    if(buffer){buffer.put(address,{ fieldId: field.id, entityId, value: next },next);dirty.current=false;forgetInput(session.csrfToken,address);return;}
    const sent=localRef.current;setError(''); setSaving(true); try { await onChange({ fieldId: field.id, entityId, value: next });if(localRef.current===sent){dirty.current=false;forgetInput(session.csrfToken,address);} } catch (e) { setError((e as Error).message); } finally {setSaving(false);}
  }
  function blur() {
    if (local === display(value)&&!meta?.needsReview&&!meta?.conflict) return;
    let next: Value = local.trim() || null;
    if (field.type.endsWith('-list')) next = local.split(/[;\n]+/).map(s=>s.trim()).filter(Boolean);
    if (field.type === 'integer' && next !== null && /^\d+$/.test(local)) next = Number(local);
    void save(next);
  }
  const catalog = registry.catalogs.fieldCatalogs[field.id];
  const options = catalog ? (registry.catalogs.lists[catalog] ?? []).map(e => ({ value:e.code,label:`${e.code} · ${e.label}` })) : [];
  let references: { id:string; label:string }[] | null = null;
  if (field.key === 'goodsIds') references = session.draft.goods.map((g,i)=>({id:g.id,label:`Товар ${i+1}: ${g.description || 'без названия'}`}));
  if (field.key === 'documentIds') references = session.documents.map(d=>({id:d.id,label:d.name}));
  if (field.key === 'sourceLineIds') references = Object.values(session.draft.sourceLines).map(l=>({id:l.id,label:l.quote || l.id}));
  if (field.key === 'evidenceIds') references = Object.entries(session.evidence).map(([id,e])=>({id,label:`${e.documentName}: ${e.quote}`}));
  const id = domId(address);
  const controls = references ? <><div className="reference-options" id={id} tabIndex={-1}>{references.length === 0 ? <span className="muted">{'Сначала добавьте строки соответствующего раздела.'}</span> : references.map(option=><label key={option.id}><input type="checkbox" disabled={busy || saving} checked={Array.isArray(value) && value.includes(option.id)} onChange={e=>void save(e.target.checked ? [...(Array.isArray(value)?value:[]),option.id] : (Array.isArray(value)?value:[]).filter(v=>v!==option.id))}/><span>{option.label}</span></label>)}</div>{referenceAction}</>
    : field.type === 'boolean' ? <select id={id} disabled={busy || saving || fixed} value={value === null?'':value?'yes':'no'} onChange={e=>void save(e.target.value===''?null:e.target.value==='yes')}><option value="">{meta?.status==='auto_unavailable'?'не удалось заполнить автоматически':'Выберите ответ'}</option><option value="yes">Да</option><option value="no">Нет</option></select>
    : field.type === 'enum' ? <select id={id} value={local} disabled={busy || saving || fixed} onChange={e=>void save(e.target.value || null)}><option value="">Выберите значение</option>{field.values?.map(v=><option value={v} key={v}>{roles[v] || enumLabels[v] || v}</option>)}</select>
    : options.length>0 && !fixed ? <SearchSelect id={id} value={local} options={options} allowText disabled={busy || saving} invalid={!!error || errors.length>0} describedBy={errors.length || error ? `${id}-error`:undefined} placeholder={meta?.status==='auto_unavailable'?'не удалось заполнить автоматически':'Выберите значение'} onSelect={next=>{dirty.current=false;forgetInput(session.csrfToken,address);setLocal(next);localRef.current=next;void save(next||null);}}/>
    : field.type === 'date' ? <input id={id} type="date" disabled={busy || saving} readOnly={fixed} value={local} onChange={e=>{dirty.current=true;localRef.current=e.target.value;setLocal(e.target.value);rememberInput(session.csrfToken,address,e.target.value);}} onBlur={blur} aria-invalid={!!error || errors.length>0} aria-describedby={errors.length || error ? `${id}-error`:undefined}/>
    : <AutoTextarea id={id} disabled={busy || saving} readOnly={fixed} multiline={field.type.endsWith('-list')} placeholder={meta?.status==='auto_unavailable'?'не удалось заполнить автоматически':undefined} inputMode={['decimal','integer'].includes(field.type)?'decimal':undefined} value={local} onChange={e=>{dirty.current=true;localRef.current=e.target.value;setLocal(e.target.value);rememberInput(session.csrfToken,address,e.target.value);}} onBlur={blur} aria-invalid={!!error || errors.length>0} aria-describedby={errors.length || error ? `${id}-error`:undefined}/>;
  function pick(candidateId:string,chosen:Value) {
    if(buffer){buffer.put(address,{fieldId:field.id,entityId,...(candidateId===manualChoice?{value:chosen}:{candidateId})},chosen);return;}
    setSaving(true);void onChange({fieldId:field.id,entityId,...(candidateId===manualChoice?{value:chosen}:{candidateId})}).then(()=>{dirty.current=false;forgetInput(session.csrfToken,address);}).catch(e=>setError(e.message)).finally(()=>setSaving(false));
  }
  const kindOf=documentKindLabels(session.documents,registry.catalogs.lists.documentKinds);
  // Sources: every document value found for the field; reference sources (TN VED, NBK) carry a link.
  // The source panel shows enum and catalogue values by their names, as the control does.
  const readable=(v:Value)=>field.type==='enum'&&typeof v==='string'?(roles[v]||enumLabels[v]||v):catalog&&typeof v==='string'?(options.find(o=>o.value===v)?.label??v):display(v);
  const sourceRows:SourceRow[] = choices.length>0 ? choices.map(c=>({key:c.id,document:c.id===manualChoice?'Введено вручную':sourceFiles(c.evidenceIds??[],session.evidence,kindOf).join(', ')||'Источник недоступен',files:c.id===manualChoice?undefined:sourceLinks(c.evidenceIds??[],session.evidence,kindOf),value:`${readable(c.value)}${c.unit==='kg'?' кг':''}`,current:meta?.candidateId?meta.candidateId===c.id:JSON.stringify(c.value)===JSON.stringify(value),onPick:fixed?undefined:()=>pick(c.id,c.value)}))
    : rejected.length>0 ? rejected.map(c=>({key:c.id,document:sourceFiles(c.evidenceIds??[],session.evidence,kindOf).join(', ')||'Источник недоступен',files:sourceLinks(c.evidenceIds??[],session.evidence,kindOf),value:`${readable(c.value)}${c.unit==='kg'?' кг':''}`,note:c.issues.length?`не подтверждено: ${c.issues.join(' ')}`:'не подтверждено документом',current:renderedValue!==''&&JSON.stringify(c.value)===JSON.stringify(value),pickLabel:'Подставить',onPick:fixed?undefined:()=>void save(c.value)}))
    : sources.map((source,index)=>({key:`source-${index}`,document:source.documentName,files:['tnved','nbk'].includes(source.kind||'')?undefined:sourceLinks([sourceIds[index]],session.evidence,kindOf),value:['tnved','nbk'].includes(source.kind||'')?source.quote:readable(value)||'—',current:renderedValue!=='',link:source.url?{href:source.url,label:source.kind==='nbk'?'Курсы НБК':'Первоисточник ЕЭК'}:undefined}));
  const warningOnly = !error && errors.length > 0 && errors.every(e => e.severity === 'warning');
  return <div className={`field-row ${errors.length || error ? 'has-error':''}${warningOnly ? ' has-warning' : ''}${conflict?' has-conflict':''}`} data-address={address}>
    <label className="field-label" htmlFor={id}>{field.label}{active && <span className="required" aria-label="обязательное поле"> *</span>}<span className="field-location">{field.dtGraphs.length>0?`ДТ ${field.dtGraphs.join(', ')}`:''}{field.dtsFields?.length?` · ДТС ${field.dtsFields.join(', ')}`:''}</span></label>
    <div className="field-control"><div className="field-input">{controls}{!references&&<SourceButton rows={sourceRows} disabled={busy || saving}/>}</div><div className="field-meta"><span className="value-status">{meta?.status==='manual'?'Введено вручную':meta?.status==='selected'?'Выбран источник':meta?.status==='nbk'?'Получено из НБК':meta?.status==='current_date'?'Текущая дата':meta?.status==='reference'?'Подобрано по справочнику':meta?.status==='linked'?(field.key==='calculationDate'?'Из даты составления':field.scope==='rate'?(field.key==='date'?'Из даты составления':'Требует подтверждения'):'Из массы / количества товара'):meta?.rule==='transport_document'?'По виду транспортного документа':meta?.status==='profile'?'По умолчанию':meta?.status==='auto'?'Из документов':fixed?'Заполняет система':value===null?'Не заполнено':''}</span></div>{meta?.tnved && ['ambiguous','not_found','missing_name'].includes(meta.tnved.status) && !['manual','selected'].includes(meta.status) && <Notification kind="warning" id={`${id}|tnved|${meta.tnved.message}`} onOpen={()=>focusElement(id)}><b>{field.label}. </b>{meta.tnved.message}{(meta.tnved.total ?? 0)>12?' Показаны первые 12 позиций.':''}</Notification>}{warnings.length>0 && <Notification kind="warning" id={`${id}|candidates|${warnings.join(' ')}`} onOpen={()=>focusElement(id)}><b>{field.label}. </b>{warnings.join(' ')}</Notification>}{error ? <FieldError fieldId={id} label={field.label} message={error}/> : errors.length>0 && <span className="visually-hidden" id={`${id}-error`}>{[...new Set(errors.map(e=>e.message))].join(' ')}</span>}</div>
  </div>;
}
export const enumLabels: Record<string,string> = { addition:'Начисление',deduction:'Вычет',indirect:'Косвенный платёж',invoiceValue:'По стоимости товаров',netMass:'По массе нетто',grossMass:'По массе брутто',equal:'Поровну',manual:'Вручную',freight:'Перевозка до места ввоза',insurance:'Страхование',loading:'Погрузка',sellingCommission:'Комиссионные продавцу',containersCost:'Тара',packingCost:'Упаковка',buyerMaterials:'Материалы покупателя',buyerTools:'Инструменты покупателя',buyerConsumables:'Расходные материалы покупателя',buyerEngineering:'Проектирование',royalties:'Лицензионные платежи',resaleProceeds:'Доход от перепродажи',postImportWork:'Работы после ввоза',inlandTransport:'Перевозка после ввоза',importTaxes:'Включённые налоги',indirectPayments:'Косвенные платежи',advalorem:'Процент от стоимости',specific:'Специфическая ставка',combined:'Максимум: процент или специфическая',combined_sum:'Процент + специфическая',alternative_minimum:'Минимум: процент или комбинированная',net_mass:'Масса нетто, кг',goods_quantity:'Количество товара в единице ставки',engine_displacement:'Суммарный объём двигателей, см³' };
