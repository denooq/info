import {useState} from 'react';
import {FieldRow,required} from './FieldRow';
import {GraphCard} from './GraphCard';
import {GraphTextEditor} from './GraphTextEditor';
import {TnvedSearch} from './TnvedSearch';
import {SourcePopover} from './SourcePopover';
import {SourceButton,type SourceRow} from './Controls';
import {SplitEditor} from './DraftEditors';
import {focusReviewIssue} from './ReviewValidation';
import {GraphRateEditor} from './GraphRateEditor';
import {TariffInfo} from './TariffInfo';
import {GoodsGrouping} from './GoodsGrouping';
import {CostsTable,DeclarationParameters,GoodsParameters,PaymentsBlock} from './CalculationInputs';
import {DATA_TABS,GOODS_GRAPHS,GRAPH_NOTES,TABS,TAB_BLOCKS,tabOfError,type Tab} from './tabs';
import type {CompactGraphValue,Entity,FieldChange,Graph,ProcessingError,Registry,Session} from './types';

const transportFailureLabels={timeout:'истекло время ожидания ответа',dns:'не удалось найти адрес сервера',connect:'не удалось установить соединение',tls:'ошибка защищённого соединения',send:'не удалось отправить запрос',receive:'ответ не получен',network:'сетевая ошибка'} as const;

export type DataTab='parties'|'transport'|'goods'|'costs';
type Props={session:Session;registry:Registry;tab:DataTab;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;onEntity:(b:Record<string,unknown>)=>Promise<void>;onTab:(tab:Tab)=>void;onCalculate:()=>void;onRates:()=>void;onManualRate:(currency:string,value:string)=>Promise<void>;onRetryMapping:()=>void;ratesLoading:boolean;ratesError:string;errors:string[]};

/** One data tab of DT40: the graphs of the agreed blocks as rows; goods are listed as blocks one under another. */
export function ReviewPage(props:Props) {
  const {session:original,registry,busy,tab}=props;const [error,setError]=useState('');const [otherPerson,setOtherPerson]=useState<string[]>([]);
  const validation=mergeValidation(original.reviewValidation??original.validation,original.calculationValidation);const session={...original,validation};
  const failedMappingJob=session.jobs.find(job=>job.kind==='mapping'&&job.status==='failed');
  const mappingJobError=!!failedMappingJob&&!!session.error&&failedMappingJob.error?.code===session.error.code&&failedMappingJob.error.message===session.error.message;
  const terminalMappingFailures=['failed','completed_with_errors'].includes(session.graphMappingOutcome??'')?(session.graphMappingFailures??[]):[];
  const mappingError:ProcessingError|null=session.error?.code.startsWith('MAPPING_')?session.error:mappingJobError?session.error:terminalMappingFailures.length>0?{
    code:'MAPPING_PARTIAL_FAILURE',
    message:'Сопоставление завершилось с ошибками проверки ответа. Успешные значения и ваши правки сохранены.',
    details:{mappingModel:terminalMappingFailures[0].mappingModel,requestBytes:terminalMappingFailures[0].requestBytes,windowIndex:terminalMappingFailures[0].window},
  }:null;
  const mappingRunning=session.phase==='recognizing'&&session.jobs.some(job=>job.kind==='mapping'&&['queued','running'].includes(job.status));
  const mappingStopped=session.graphMappingOutcome==='failed'||mappingJobError;
  const showValidationErrors=!mappingError&&!mappingRunning;
  function mappingFailureReason(failure:NonNullable<Session['graphMappingFailures']>[number]) {
    const diagnostic=failure.diagnostics;
    const parts=[
      diagnostic?.schemaStage,
      diagnostic?.schemaKeyword,
      diagnostic?.dataPath?.length?`путь ${diagnostic.dataPath.join('.')}`:null,
      diagnostic?.schemaMissingProperties?.length?`нет полей: ${diagnostic.schemaMissingProperties.join(', ')}`:null,
      diagnostic?.schemaAdditionalProperties?.length?`лишние поля: ${diagnostic.schemaAdditionalProperties.join(', ')}`:null,
      diagnostic?.schemaExpectedType?.length?`ожидался тип ${diagnostic.schemaExpectedType.join('|')}`:null,
      diagnostic?.schemaActualType?`получен тип ${diagnostic.schemaActualType}`:null,
      diagnostic?.schemaAllowedValues?.length?`допустимые значения: ${diagnostic.schemaAllowedValues.join(', ')}`:null,
    ].filter(Boolean);
    return parts.join('; ');
  }
  const grossProposal=session.validation.errors.find(e=>e.code==='GROSS_DISTRIBUTION');
  async function entity(body:Record<string,unknown>){setError('');try{await props.onEntity(body);}catch(e){setError((e as Error).message);}}
  const graphsById=new Map((registry.graphs?.graphs??[]).map(g=>[g.id,g]));
  function rowFor(input:CompactGraphValue['inputs'][number]):Record<string,unknown>|undefined {
    const field=registry.fields.fields.find(f=>f.id===input.fieldId);if(!field)return;
    if(field.scope==='declaration')return {...session.draft.declaration,[field.key]:input.value};
    const collection=registry.fields.scopes[field.scope]?.collection;const rows=collection?session.draft[collection as keyof Session['draft']]:null;
    if(!Array.isArray(rows))return;const row=rows.find(r=>r.id===input.entityId);return row?{...row,[field.key]:input.value}:undefined;
  }
  function shown(item:CompactGraphValue,list:CompactGraphValue['inputs'],goods?:Entity) {
    return list.filter(input=>{
      const field=registry.fields.fields.find(f=>f.id===input.fieldId);const row=rowFor(input);if(!field||!row)return false;
      // Goods inputs belong to their goods block; graph 6 on "Перевозка" keeps only the shipment inputs.
      if(field.scope==='goods'&&(!goods||input.entityId!==goods.id))return false;
      if(typeof field.requiredWhen!=='boolean'&&!required(field.requiredWhen,row))return false;
      if(item.graphId==='23'&&['source','confirmed'].includes(field.key)&&row.confirmed===true&&session.draft.fieldStates[input.address]?.status==='nbk')return false;
      return true;
    });
  }
  const fieldRow=(input:CompactGraphValue['inputs'][number])=>{const field=registry.fields.fields.find(f=>f.id===input.fieldId)!;return <FieldRow key={input.address} field={field} row={rowFor(input)!} entityId={input.entityId} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/>;};
  function controls(item:CompactGraphValue,goods?:Entity) {
    const inputs=shown(item,item.inputs,goods);
    if(item.graphId==='31'&&goods)return <ContainerPicker goods={goods} containers={Array.isArray(session.draft.declaration.containerNumbers)?session.draft.declaration.containerNumbers.map(String):[]} review={!!session.draft.fieldStates[`goods/${goods.id}/containerNumbers`]?.needsReview} busy={busy} onChange={props.onChange}/>;
    if(item.graphId==='19')return <>{inputs.length>0&&<div className="compact-controls single">{inputs.map(fieldRow)}</div>}<div className="compact-meta"><span>Графа 19: {item.value??'0'} — {item.value==='1'?'в контейнере':'без контейнера'}</span></div></>;
    if(item.kind==='popup-fields')return <GraphPopupEditor item={item} inputs={shown(item,item.popupInputs??[],goods)} render={fieldRow} busy={busy}/>;
    if(item.graphId==='41'&&goods)return <UnitEditor item={item} goods={goods} inputs={inputs.filter(input=>input.fieldId!=='goods.additionalUnit')} render={input=>{const field=registry.fields.fields.find(f=>f.id===input.fieldId)!;return <FieldRow key={input.address} field={field} row={rowFor(input)!} entityId={input.entityId} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/>;}} busy={busy} onChange={props.onChange}/>;
    if(inputs.length===0)return null;
    return <div className={`compact-controls ${inputs.length===1?'single':''}`}>{inputs.map(input=>{const field=registry.fields.fields.find(f=>f.id===input.fieldId)!;return <FieldRow key={input.address} field={field} row={rowFor(input)!} entityId={input.entityId} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/>;})}</div>;
  }
  const customsOffices=(registry.catalogs.lists.customsOffices??[]).map(entry=>({value:`${entry.code} · ${entry.label}`,label:`${entry.code} · ${entry.label}`}));
  function graph(id:string,goods?:Entity,goodsIndex=0) {
    const g=graphsById.get(id);if(!g||g.fillMode==='not_applicable')return null;
    const item=session.graphProjection?.editors?.find(e=>e.graphId===g.id&&(e.entityId===null||e.entityId===goods?.id));
    if(item?.kind==='inactive')return null;
    const suffix=goods&&goodsIndex>0?`-goods-${goodsIndex+1}`:'';const titleId=`graph-title-${g.id}${suffix}`;
    const editor=registry.editors?.graphs.find(e=>e.graphId===g.id);const text=item&&['text','code-text','signature'].includes(item.kind);
    const country=['15','16','17'].includes(g.id)?session.graphProjection?.graphs.find(row=>row.id===g.id)?.displayValue as {code?:string;name?:string}|null:null;
    const warning=!!item&&item.status==='conflict';
    const card=<GraphCard key={`${g.id}${suffix}`} graph={g} suffix={suffix} note={GRAPH_NOTES[g.id]} warning={warning}>
      {!item?<p className="muted">Нет данных редактора. Проверьте, что frontend и backend обновлены вместе.</p>:<>
        {(g.id==='9'||g.id==='14')&&<SameAsChoice key={`same-${g.id}`} item={item} busy={busy} onChange={props.onChange} other={otherPerson.includes(g.id)} onOther={value=>setOtherPerson(list=>value?[...list,g.id]:list.filter(id=>id!==g.id))}/>}
        {['15','16','17'].includes(g.id)?<p className="graph-country-name">{country?.name??item.value??'не удалось заполнить автоматически'}</p>:g.id==='23'?<GraphRateEditor session={session} busy={busy} loading={props.ratesLoading} error={props.ratesError} onManual={props.onManualRate}/>:controls(item,goods)}
        {text&&!((g.id==='9'||g.id==='14')&&mirrored(item)&&!otherPerson.includes(g.id))&&<GraphTextEditor key={item.address} item={item} graph={g} session={session} registry={registry} busy={busy} hint={item.hint??editor?.hint??undefined} onChange={props.onChange} showValidationErrors={showValidationErrors} titleId={titleId} suggestions={g.id==='29'?customsOffices:undefined}/>}
        {item.kind==='readonly'&&!['15','16','17'].includes(g.id)&&<><input className="graph-readonly" aria-labelledby={titleId} readOnly value={item.value??'не удалось заполнить автоматически'}/><div className="compact-meta"><span>Заполняет система</span></div></>}
        {g.id==='33'&&goods&&<><TnvedSearch row={goods} busy={busy} onSelect={props.onChange}/>{goods._tariff&&<SourcePopover label="Ставка и единицы ТН ВЭД"><TariffInfo row={goods}/></SourcePopover>}</>}
        {g.id==='31'&&goods&&<details className="compact-grouping"><summary>Состав товара</summary>{Array.isArray(goods.sourceLineIds)&&goods.sourceLineIds.length>1&&<SplitEditor row={goods} session={session} busy={busy} onSave={entity}/>}<GoodsGrouping session={session} busy={busy} onMerge={entity}/></details>}
        {g.id==='41'&&goods?.additionalUnitRequired===false&&<p className="graph-state">Дополнительная единица не требуется.</p>}
      </>}
    </GraphCard>;
    const children=(registry.graphs?.graphs??[]).filter(child=>child.parentGraph===g.id&&['15a','17a'].includes(child.id)).map(childGraph);
    const total=g.id==='22'?<section key="invoice-total" className="graph-row" id="invoice-total"><div className="graph-label"><span className="graph-number">Графа 22</span><h3>Общая сумма по счёту</h3></div><div className="graph-value"><input className="graph-readonly" readOnly aria-label="Общая сумма по счёту" value={`${String(session.draft.declaration.invoiceTotal??'—')} ${String(session.draft.declaration.invoiceCurrency??'')}`.trim()}/></div></section>:null;
    return [card,...children,total];
  }
  function childGraph(g:Graph) {
    const country=session.graphProjection?.graphs.find(row=>row.id===g.parentGraph)?.displayValue as {code?:string;name?:string}|null;
    const fieldId=g.id==='15a'?'declaration.dispatchCountry':g.id==='17a'?'declaration.destinationCountry':null;
    const projected=fieldId?session.graphProjection?.graphs.find(row=>row.id===g.id)?.entries.find(entry=>entry.fieldId===fieldId):undefined;
    const field=fieldId?registry.fields.fields.find(candidate=>candidate.id===fieldId):undefined;
    return <GraphCard key={g.id} graph={g}>
      {g.id==='15a'&&field&&projected?<div className="compact-controls single"><FieldRow field={field} row={{...session.draft.declaration,[field.key]:projected.value}} entityId={null} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/></div>:<input className="graph-readonly" readOnly aria-label={g.title} value={[projected?.value??country?.code,country?.name].filter(Boolean).join(' · ')||'не удалось заполнить автоматически'}/>}
    </GraphCard>;
  }
  function block(title:string,content:React.ReactNode,action?:React.ReactNode) {
    return <section className="graph-block" key={title} aria-label={title}><div className="graph-block-head"><h2>{title}</h2>{action}</div>{content}</section>;
  }
  // Only errors of calculation graphs block the step; warnings stay visible.
  const tabErrors=validation.errors.filter(e=>tabOfError(e)===tab);
  const firstIssue=tabErrors.find(e=>e.severity!=='warning')??tabErrors[0];
  const blockingCount=tabErrors.filter(e=>e.severity!=='warning').length;const warningCount=tabErrors.length-blockingCount;
  const position=DATA_TABS.indexOf(tab);const previous=position>0?DATA_TABS[position-1]:'documents';const next=position<DATA_TABS.length-1?DATA_TABS[position+1]:null;
  const label=(id:Tab)=>TABS.find(item=>item.id===id)?.label??id;
  return <div className="review-page" data-tab={tab}><h2 className="visually-hidden">Проверьте данные декларации</h2>
    {(error||(!mappingError&&(props.errors.length>0||!!session.error)))&&<div className="notice error" role="alert">{error||props.errors.join(' ')||session.error?.message}</div>}
    {mappingError&&<div className="notice error mapping-failure" role="alert"><div><strong>{mappingStopped?'Сопоставление документов остановилось.':'Сопоставление завершилось с ошибками.'}</strong> {mappingError.message}<p>Распознанный текст сохранён; повторная загрузка документов не нужна.</p>{terminalMappingFailures.length>0&&<><p>Обработано окон: {session.mappingWindowProgress?.completed??'—'}; вызовов AI: {session.mappingWindowProgress?.calls??'—'}; исправлений: {session.mappingWindowProgress?.repairs??'—'}; окон с ошибками: {terminalMappingFailures.length}.</p><details className="mapping-failure-details"><summary>Причины по окнам ({terminalMappingFailures.length})</summary><ul>{terminalMappingFailures.map((failure,index)=><li key={`${failure.window??index}-${failure.code}`}>Окно {failure.window===undefined?index+1:failure.window+1}: {failure.code}{mappingFailureReason(failure)?` — ${mappingFailureReason(failure)}`:''}</li>)}</ul></details></>}{mappingError.details?.transportCode&&<p>Сетевой сбой: {transportFailureLabels[mappingError.details.transportCode]}{mappingError.details.transportErrno!==undefined?` (код cURL ${mappingError.details.transportErrno})`:''}{mappingError.details.transportElapsedMs!==undefined?`; прошло ${mappingError.details.transportElapsedMs} мс`:''}{mappingError.details.transportConnectMs!==undefined?`; соединение ${mappingError.details.transportConnectMs} мс`:''}.</p>}{mappingError.details?.providerStatus!==undefined&&<p>Ответ Mistral: HTTP {mappingError.details.providerStatus}{mappingError.details.providerCode?`, код ${mappingError.details.providerCode}`:''}{mappingError.details.providerType?`, ${mappingError.details.providerType}`:''}{mappingError.details.mappingModel?` · модель ${mappingError.details.mappingModel}`:''}.</p>}{mappingError.details?.providerParam&&<p>Параметр: {mappingError.details.providerParam}.</p>}{mappingError.details?.providerMessage&&<p>Причина Mistral: {mappingError.details.providerMessage}</p>}{mappingError.details?.requestBytes!==undefined&&<p>Размер запроса: {mappingError.details.requestBytes.toLocaleString('ru-RU')} байт{mappingError.details.effectiveContextBytes!==undefined?`; лимит окна ${mappingError.details.effectiveContextBytes.toLocaleString('ru-RU')} байт`:''}{mappingError.details.windowIndex!==undefined?`; окно ${mappingError.details.windowIndex+1}`:''}.</p>}{mappingError.details?.fallbackCount!==undefined&&<p>Уменьшений размера окна: {mappingError.details.fallbackCount}/3.</p>}{mappingError.details?.measuredBytes!==undefined&&mappingError.details.limitBytes!==undefined&&<p>Размер запроса: {mappingError.details.measuredBytes.toLocaleString('ru-RU')} байт; лимит: {mappingError.details.limitBytes.toLocaleString('ru-RU')} байт.</p>}{mappingError.details?.requiredWindows!==undefined&&mappingError.details.limitWindows!==undefined&&<p>Нужно окон: {mappingError.details.requiredWindows}; доступно: {mappingError.details.limitWindows}.</p>}</div>{mappingError.code!=='MAPPING_OCR_CACHE_REQUIRED'&&<button className="secondary" disabled={busy||mappingRunning} onClick={props.onRetryMapping}>Повторить сопоставление</button>}</div>}
    {mappingRunning&&<div className="notice mapping-progress" role="status">{(session.mappingWindowProgress?.contextFallbacks??0)>0?`Продолжаем сопоставление меньшими окнами (${session.mappingWindowProgress?.contextFallbacks}/3, лимит ${session.mappingWindowProgress?.effectiveContextBytes?.toLocaleString('ru-RU')} байт)…`:'Сопоставляем распознанные документы…'} Обработано окон: {session.mappingWindowProgress?.completed??0}.</div>}
    {session.migrationNotices?.map(notice=><details className="notice compact-migration" key={notice.id}><summary>{notice.message}</summary>{notice.changes.map(c=><p key={c.address}>{c.address}: {String(c.previous??'—')} → {String(c.current??'не определено')}</p>)}</details>)}
    {session.documents.some(d=>d.status==='error')&&<p className="notice">Часть документов не распознана. Заполните оставшиеся графы вручную или повторите эти файлы на странице документов.</p>}
    {tab==='parties'&&TAB_BLOCKS.parties.map(b=>block(b.title,b.graphs.flatMap(id=>graph(id)??[])))}
    {tab==='transport'&&TAB_BLOCKS.transport.map(b=>block(b.title,b.graphs.flatMap(id=>graph(id)??[])))}
    {tab==='goods'&&<div className="goods-blocks">
      <div className="goods-toolbar"><span className="muted">Товаров: {session.draft.goods.length}</span><button type="button" className="primary" disabled={busy} onClick={()=>void entity({scope:'goods',action:'add'})}>+ Добавить товар</button></div>
      {grossProposal&&<div className="notice warning gross-distribution" role="status"><span>{grossProposal.message}</span><button type="button" disabled={busy} onClick={()=>void entity({scope:'goods',action:'distribute-gross'})}>Распределить</button></div>}
      {session.draft.goods.map((goods,index)=><article className="goods-block" key={goods.id} id={`goods-block-${goods.id}`} aria-label={`Товар ${index+1}`}>
        <header className="goods-head"><b>Товар {index+1}</b><span className="goods-head-description">{String(goods.description??'Без описания')}</span><span className="goods-head-code">{goods.commodityCode?`ТН ВЭД ${String(goods.commodityCode)}`:'код не указан'}</span>
          <button type="button" className="icon-button" disabled={busy||session.draft.goods.length<2} aria-label={`Удалить товар ${index+1}`} onClick={()=>{if(window.confirm(`Удалить товар ${index+1}? Его графы будут удалены.`))void entity({scope:'goods',action:'remove',id:goods.id});}}>×</button></header>
        {GOODS_GRAPHS.flatMap(id=>graph(id,goods,index)??[])}
        <GoodsParameters session={session} registry={registry} busy={busy} goods={goods} showValidationErrors={showValidationErrors} onChange={props.onChange}/>
      </article>)}
    </div>}
    {tab==='costs'&&<>
      {TAB_BLOCKS.costs.map(b=>block(b.title,b.graphs.flatMap(id=>graph(id)??[])))}
      {block('Таможенная стоимость',<><CostsTable session={session} registry={registry} busy={busy} showValidationErrors={showValidationErrors} onChange={props.onChange} onEntity={entity}/><DeclarationParameters session={session} registry={registry} busy={busy} showValidationErrors={showValidationErrors} onChange={props.onChange}/><DtsQuestionnaire session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/></>,<button type="button" className="secondary" disabled={busy} onClick={()=>void entity({scope:'cost',action:'add'})}>+ Добавить расход</button>)}
      {block('Уплата · графа B',<PaymentsBlock session={session} registry={registry} busy={busy} showValidationErrors={showValidationErrors} onChange={props.onChange} onEntity={entity}/>)}
    </>}
    <div className="review-footer"><div>{tabErrors.length>0&&<><strong>{blockingCount>0?`Ошибок на вкладке: ${blockingCount}`:''}{blockingCount>0&&warningCount>0?' · ':''}{warningCount>0?`предупреждений: ${warningCount}`:''}</strong>{firstIssue&&<button className="text-button" onClick={()=>focusReviewIssue(firstIssue,session,registry)}>{firstIssue.severity==='warning'?'Перейти к первому предупреждению':'Перейти к первой ошибке'}</button>}</>}</div>
      <div className="footer-buttons"><button className="secondary" disabled={busy} onClick={()=>props.onTab(previous)}>← {label(previous)}</button>
        {next?<button className="primary" disabled={busy} onClick={()=>props.onTab(next)}>Далее: {label(next)} →</button>:<button className="primary" disabled={busy||props.ratesLoading||!validation.valid} onClick={props.onCalculate}>К расчёту</button>}</div></div>
  </div>;
}

/** Graphs 9 and 14 repeat graph 8 while they have no own text (backend mirror). */
const mirrored=(item:CompactGraphValue)=>item.mirrorOf==='8';

/** Graphs 9 and 14: the same person as the consignee of graph 8 (the graph repeats it) or another person typed in the graph. */
function SameAsChoice({item,busy,onChange,other,onOther}:{item:CompactGraphValue;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;other:boolean;onOther:(value:boolean)=>void}) {
  const [error,setError]=useState('');const same=mirrored(item)&&!other;
  async function choose(value:string){setError('');if(value==='other'){onOther(true);return;}onOther(false);if(mirrored(item))return;try{await onChange({fieldId:'graph.text',graphId:item.graphId,entityId:null,mirror:true});}catch(e){setError((e as Error).message);}}
  return <div className="same-as-choice"><select aria-label={`Графа ${item.graphId}: лицо`} value={same?'same':'other'} disabled={busy} onChange={e=>void choose(e.target.value)}><option value="same">Совпадает с получателем (графа 8)</option><option value="other">Другое лицо</option></select>
    {same&&<p className="graph-mirror-value">{item.value??'Графа 8 ещё не заполнена'}</p>}{error&&<span className="field-error" role="alert">{error}</span>}</div>;
}

const DTS_KEYS=['dtsRelatedParties','dtsRelationInfluence','dtsCloseToTestValue','dtsBuyerRestrictions','dtsSaleConditions','dtsRoyalties','dtsResaleProceeds'];
const DTS_FOLLOW_UPS=['dtsRelationInfluence','dtsCloseToTestValue'];

/** DTS questionnaire 7a-9b: answers default to "No"; 7b and 7c open only after "Yes" in 7a. */
function DtsQuestionnaire({session,registry,busy,onChange,showValidationErrors}:{session:Session;registry:Registry;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;showValidationErrors:boolean}) {
  const fields=DTS_KEYS.map(key=>registry.fields.fields.find(f=>f.id===`declaration.${key}`)).filter((f):f is NonNullable<typeof f>=>!!f);
  if(fields.length===0)return null;
  const related=session.draft.declaration.dtsRelatedParties===true;
  return <section className="form-section dts-questionnaire" id="section-dts" aria-labelledby="dts-heading"><h2 id="dts-heading">ДТС: опросник</h2><p className="muted">По умолчанию на все вопросы ответ «Нет». Измените ответ, если условие выполняется.</p>
    <div className="fields-grid">{fields.map(f=><FieldRow key={f.id} field={f} row={session.draft.declaration} entityId={null} session={session} registry={registry} busy={busy||(DTS_FOLLOW_UPS.includes(f.key)&&!related)} onChange={onChange} showValidationErrors={showValidationErrors}/>)}</div>
  </section>;
}

export function documentsWord(count:number):string {
  const tens=count%100,ones=count%10;
  if(tens>=11&&tens<=14)return 'документов';
  return ones===1?'документ':ones>=2&&ones<=4?'документа':'документов';
}

type Validation=Session['validation'];
/** Review gate shows graph errors and calculation-input errors together; the latter always block. */
export function mergeValidation(review:Validation,calculation:Validation|undefined):Validation {
  if(!calculation)return review;
  const seen=new Set(review.errors.map(error=>`${error.address}|${error.code}`));
  // Missing rates belong to graph 23, where the rate is entered.
  const extra=calculation.errors.map(error=>error.address==='rates'||error.address.startsWith('rate/')?{...error,address:'graph/23/_',graphId:'23'}:error).filter(error=>{const key=`${error.address}|${error.code}`;if(seen.has(key))return false;seen.add(key);return true;}).map(error=>({...error,severity:'blocking' as const}));
  const errors=[...review.errors,...extra];const warnings=errors.filter(error=>error.severity==='warning').length;
  return {...review,valid:review.valid&&extra.length===0,count:errors.length,blocking:errors.length-warnings,warnings,errors};
}

/** Graph 41 as one field «количество/обозначение/код»: the quantity is typed, the unit comes from TN VED; other allowed units are in the arrow window. */
function UnitEditor({item,goods,inputs,render,busy,onChange}:{item:CompactGraphValue;goods:Entity;inputs:CompactGraphValue['inputs'];render:(input:CompactGraphValue['inputs'][number])=>React.ReactNode;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const unit=typeof goods.additionalUnit==='string'?goods.additionalUnit:null;
  if(!unit)return inputs.length>0?<div className="compact-controls single">{inputs.map(render)}</div>:null;
  const rows:SourceRow[]=[{key:'current',document:'Текущая единица',value:(item.value??'').replace(/^[^/]*\//,''),current:true},...item.choices.map(choice=>({key:choice.id,document:'Допустимая единица ТН ВЭД',value:choice.label??choice.value,current:false,onPick:()=>void onChange({fieldId:'goods.additionalUnit',entityId:goods.id,value:choice.unit??''})}))];
  return <div className="compact-controls unit-editor">
    {inputs.map(render)}
    <div className="unit-choice"><span className="unit-label">{(item.value??'').replace(/^[^/]*\//,'')}</span>{item.choices.length>0&&<SourceButton rows={rows} disabled={busy} label="Единицы графы 41"/>}</div>
    <div className="compact-meta"><span>Графа 41: {item.value||'не заполнена'}</span></div>
  </div>;
}

/** Graphs 20, 30 and 36: the graph text is composed from the fields of its window ("CPT АЛМАТЫ", "11, 55400, KZ05VSY00003769", "ООООZОО"). */
function GraphPopupEditor({item,inputs,render,busy}:{item:CompactGraphValue;inputs:CompactGraphValue['inputs'];render:(input:CompactGraphValue['inputs'][number])=>React.ReactNode;busy:boolean}) {
  // An empty graph opens its window at once: the fields are what has to be filled.
  const [open,setOpen]=useState(!item.value);
  const label=`Графа ${item.graphId}`;
  return <div className="popup-editor">
    <div className="popup-editor-value"><input className="graph-readonly" readOnly aria-label={`${label}: значение`} value={item.value??''} placeholder="не заполнена"/>
      <button type="button" className="secondary" disabled={busy&&!open} aria-expanded={open} onClick={()=>setOpen(value=>!value)}>{open?'Готово':'Изменить'}</button></div>
    {open&&<div className="popup-editor-panel" role="dialog" aria-label={label}><div className="compact-controls">{inputs.map(render)}</div></div>}
  </div>;
}

/** Graph 31: the containers of the goods item, chosen from the shipment list on the transport tab (one item may sit in several). */
function ContainerPicker({goods,containers,review,busy,onChange}:{goods:Entity;containers:string[];review:boolean;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  if(containers.length===0)return null;
  const chosen=Array.isArray(goods.containerNumbers)?goods.containerNumbers.map(String):[];
  const toggle=(number:string)=>void onChange({fieldId:'goods.containerNumbers',entityId:goods.id,value:chosen.includes(number)?chosen.filter(n=>n!==number):[...chosen,number]});
  return <fieldset className={`container-picker${review&&chosen.length===0?' needs-review':''}`} data-address={`goods/${goods.id}/containerNumbers`}><legend>Контейнер</legend>
    {containers.map(number=><label key={number}><input type="checkbox" checked={chosen.includes(number)} disabled={busy} onChange={()=>toggle(number)}/>{number}</label>)}
    {chosen.length===0&&<span className="field-hint">Выберите контейнер товара</span>}
  </fieldset>;
}
