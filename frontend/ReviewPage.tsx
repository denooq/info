import {useState} from 'react';
import {FieldRow,required} from './FieldRow';
import {GraphCard} from './GraphCard';
import {GraphTextEditor} from './GraphTextEditor';
import {SourcePopover} from './SourcePopover';
import {SourceButton,type SourceRow} from './Controls';
import {focusReviewIssue,ValidationNotifications} from './ReviewValidation';
import {GraphRateEditor} from './GraphRateEditor';
import {TariffInfo} from './TariffInfo';
import {ContainerGraph,GoodsBlocks,GraphPopupEditor,LocationInput,MARK_FACTS} from './GraphBlocks';
import {ConditionalField} from './RepeatingGroup';
import {VehicleGraph} from './VehicleGraph';
import {TnvedGraph} from './TnvedGraph';
import {PreviousDocsGraph} from './PreviousDocsGraph';
import {CostsTable,DeclarationParameters,GoodsParameters,PaymentsBlock} from './CalculationInputs';
import {DATA_TABS,GOODS_GRAPHS,GRAPH_NOTES,GRAPH_PAIRS,GRAPH_TITLES,PAIRED_GRAPHS,TABS,TAB_BLOCKS,tabOfError,type Tab} from './tabs';
import type {CompactGraphValue,Entity,FieldChange,Graph,ProcessingError,Registry,Session} from './types';
import {Notification} from './Notification';
import {useConfirm} from './Modal';
import {useGraphEditorBuffer} from './GraphEditorBuffer';
import {QuestionField} from './QuestionsTab';

const transportFailureLabels={timeout:'истекло время ожидания ответа',dns:'не удалось найти адрес сервера',connect:'не удалось установить соединение',tls:'ошибка защищённого соединения',send:'не удалось отправить запрос',receive:'ответ не получен',network:'сетевая ошибка'} as const;

export type DataTab='parties'|'transport'|'goods'|'costs';
type Props={session:Session;registry:Registry;tab:DataTab;busy:boolean;onQuestion:(key:string)=>void;onAnswer:(key:string,value:string,exclude:boolean)=>Promise<void>;onChange:(c:FieldChange)=>Promise<void>;onChanges:(c:FieldChange[])=>Promise<void>;onEntity:(b:Record<string,unknown>)=>Promise<void>;onTab:(tab:Tab)=>void;onCalculate:()=>void;onRates:()=>void;onManualRate:(currency:string,value:string,reason:string)=>Promise<void>;onRetryMapping:()=>void;ratesLoading:boolean;ratesError:string;errors:string[]};

/** One data tab of DT40: the graphs of the agreed blocks as rows; goods are listed as blocks one under another. */
export function ReviewPage(props:Props) {
  const {session:original,registry,busy,tab}=props;const [error,setError]=useState('');const [otherPerson,setOtherPerson]=useState<string[]>([]);const [modal,confirm]=useConfirm();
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
  const rowField=(fieldId:string,row:Entity)=>{const field=registry.fields.fields.find(f=>f.id===fieldId);if(!field)return null;return <FieldRow key={`${field.scope}/${row.id}/${field.key}`} field={field} row={row} entityId={row.id} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/>;};
  const fieldRow=(input:CompactGraphValue['inputs'][number])=>{const field=registry.fields.fields.find(f=>f.id===input.fieldId)!;return <FieldRow key={input.address} field={field} row={rowFor(input)!} entityId={input.entityId} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/>;};
  function controls(item:CompactGraphValue,goods?:Entity) {
    const inputs=shown(item,item.inputs,goods);
    // Block «Марки и маркировка»: each goods question with the subfields it opens, grey until «Да».
    const marks=(block:NonNullable<CompactGraphValue['blocks']>[number])=>goods&&<div className="marks-block">{MARK_FACTS.map(({fact,fields,condition})=>{
      const question=session.questions?.find(q=>q.key===`${fact}:${goods.id}`);if(!question)return null;
      const inputs=block.inputs.filter(input=>fields.includes(input.fieldId));
      return <div className="marks-fact" key={fact}><QuestionField question={question} session={session} busy={busy} onAnswer={value=>props.onAnswer(question.key,value,false)}/>
        <ConditionalField available={question.value==='yes'} condition={condition}><div className="compact-controls">{inputs.map(fieldRow)}</div></ConditionalField></div>;
    })}{block.value&&<p className="graph-hint">{block.value}</p>}</div>;
    if(item.kind==='blocks'&&goods)return <GoodsBlocks item={item} goods={goods} busy={busy} issues={showValidationErrors?session.validation.errors:[]} render={fieldRow} renderRow={rowField} renderMarks={marks} onChange={props.onChange} onEntity={entity}/>;
    // Graphs 19 and 39 show the answer of their question and a link to it instead of an own switch (DT-Facts, section 7).
    // The quota is a goods question: answered here, next to the TN VED code that decides it (DT-Facts, section 7).
    const quota=item.graphId==='39'&&goods?session.questions?.find(q=>q.key===`quota:${goods.id}`):undefined;
    // Graph 39 (DT-39 §8, UI-05): the remainder, the licence unit and the write-off open on «Да»; the summary is printed as is.
    if(quota&&goods){const fields=item.inputs.filter(input=>input.entityId===goods.id&&input.fieldId!=='goods.hasQuota');
      return <><QuestionField question={quota} session={session} busy={busy} onAnswer={value=>props.onAnswer(quota.key,value,false)}/>
        {fields.length>0&&<ConditionalField available={quota.value==='yes'} condition="Доступно, если на вопрос о квоте ответ «Да»"><div className="compact-controls">{fields.map(fieldRow)}</div></ConditionalField>}
        {item.value&&<p className="graph-hint">{item.value}</p>}</>;}
    if(item.graphId==='40'&&goods)return <PreviousDocsGraph item={item} goods={goods} session={session} busy={busy} onChange={props.onChange}/>;
    if(item.graphId==='19')return <ContainerGraph item={item} session={session} lists={registry.catalogs.lists} busy={busy} air={session.draft.transports.some(row=>row.stage==='border'&&row.mode==='40')} onChanges={props.onChanges} onEntity={entity} onQuestion={props.onQuestion}/>;
    if(item.graphId==='41'&&goods&&goods.additionalUnitRequired===false&&!item.value)return null;
    if(item.graphId==='41'&&goods)return <GraphPopupEditor item={item} inputs={shown(item,item.popupInputs??[],goods).filter(input=>input.fieldId!=='goods.additionalUnit')} render={fieldRow} busy={busy} onSave={props.onChanges} extra={<UnitChoice item={item} goods={goods} busy={busy}/>}/>;
    // Graph 30: every requisite is shown; those the kind of place does not use are grey (DT-30 §8).
    if(item.graphId==='30')return <GraphPopupEditor item={item} inputs={(item.popupInputs??[]).filter(input=>rowFor(input))} render={input=><LocationInput key={input.address} input={input} savedCode={String(session.draft.declaration.locationCode??'')} render={fieldRow}/>} busy={busy} onSave={props.onChanges}/>;
    // Graph 33 (UI-11): code and name, the pencil opens the candidates table and the catalogue search.
    if(item.graphId==='33'&&goods){const extra=inputs.filter(input=>input.fieldId!=='goods.commodityCode');return <><TnvedGraph item={item} goods={goods} session={session} busy={busy} onChange={props.onChange}/>{extra.length>0&&<div className="compact-controls">{extra.map(fieldRow)}</div>}</>;}
    // Graph 34 (UI-02): 34a always; 34b is grey until graph 36 claims a duty preference (DT-34 §8).
    if(item.graphId==='34'&&goods)return <div className="compact-controls">{item.inputs.filter(input=>input.entityId===goods.id).map(input=>{const field=registry.fields.fields.find(f=>f.id===input.fieldId);const row=rowFor(input);if(!field||!row)return null;
      if(field.key!=='preferentialOrigin')return fieldRow(input);
      return <ConditionalField key={input.address} available={typeof field.requiredWhen==='boolean'?field.requiredWhen:required(field.requiredWhen,row)} condition="Доступно при заявленной тарифной преференции">{fieldRow(input)}</ConditionalField>;})}</div>;
    // Graph 37 (DT-37 §8): the current procedure comes from graph 1 and is not changed here.
    if(item.graphId==='37')return <GraphPopupEditor item={item} inputs={shown(item,item.popupInputs??[],goods)} render={fieldRow} busy={busy} onSave={props.onChanges} lead={<p className="graph-state">Текущая процедура: {String(session.draft.declaration.procedure??'—')} (из графы 1)</p>}/>;
    if(item.kind==='popup-fields')return <GraphPopupEditor item={item} inputs={shown(item,item.popupInputs??[],goods)} render={fieldRow} busy={busy} onSave={props.onChanges}/>;
    if(inputs.length===0)return null;
    return <div className={`compact-controls ${inputs.length===1?'single':''}`}>{inputs.map(input=>{const field=registry.fields.fields.find(f=>f.id===input.fieldId)!;return <FieldRow key={input.address} field={field} row={rowFor(input)!} entityId={input.entityId} session={session} registry={registry} busy={busy} onChange={props.onChange} showValidationErrors={showValidationErrors}/>;})}</div>;
  }
  // Graph 29 (UI-02): a point is «code; KZ; name», as the city suggestions of the server; shown as «code — name».
  const customsOffices=(registry.catalogs.lists.customsOffices??[]).map(entry=>({value:`${entry.code}; KZ; ${entry.label}`,label:`${entry.code} — ${entry.label}`}));
  function graph(id:string,goods?:Entity,goodsIndex=0) {
    const g=graphsById.get(id);if(!g||g.fillMode==='not_applicable')return null;
    // Graphs 26 and 25 are lookups inside the rows of 18 and 21 (DT-18, DT-21 §8).
    if(PAIRED_GRAPHS[id])return null;
    const item=session.graphProjection?.editors?.find(e=>e.graphId===g.id&&(e.entityId===null||e.entityId===goods?.id));
    if(item?.kind==='inactive')return null;
    const suffix=goods&&goodsIndex>0?`-goods-${goodsIndex+1}`:'';const titleId=`graph-title-${g.id}${suffix}`;
    const editor=registry.editors?.graphs.find(e=>e.graphId===g.id);const text=item&&['text','code-text','signature'].includes(item.kind);
    const country=['15','16','17'].includes(g.id)?session.graphProjection?.graphs.find(row=>row.id===g.id)?.displayValue as {code?:string;name?:string}|null:null;
    const warning=!!item&&(item.status==='conflict'||session.validation.errors.some(e=>e.address===item.address&&e.code==='SOURCE_CONFLICT'));
    const vehicles=g.id==='18'||g.id==='21';const vehicleRow=vehicles?session.draft.transports.find(row=>row.stage===(g.id==='18'?'arrival':'border')):undefined;
    const card=<GraphCard key={`${g.id}${suffix}`} graph={GRAPH_TITLES[g.id]?{...g,title:GRAPH_TITLES[g.id]}:g} suffix={suffix} number={GRAPH_PAIRS[g.id]} note={GRAPH_NOTES[g.id]} warning={warning}>
      {!item?<p className="muted">Нет данных редактора. Проверьте, что frontend и backend обновлены вместе.</p>:vehicles?<VehicleGraph key={item.address} graphId={g.id as '18'|'21'} item={item} session={session} registry={registry} busy={busy} row={vehicleRow} renderRow={rowField} onChange={props.onChange} onQuestion={props.onQuestion}/>:<>
        {g.id==='14'&&<SameAsChoice key={`same-${g.id}`} item={item} busy={busy} onChange={props.onChange} other={otherPerson.includes(g.id)} onOther={value=>setOtherPerson(list=>value?[...list,g.id]:list.filter(id=>id!==g.id))}/>}
        {g.id==='16'?<p className="graph-country-name">{country?.name??(item.value||'Ожидает данные товаров')}</p>:g.id==='22'?<>{controls(item,goods)}
          <div className="graph-subrow"><span className="graph-subrow-label">Сумма по счёту</span><input className="graph-readonly" readOnly aria-label="Общая сумма по счёту" value={`${String(session.draft.declaration.invoiceTotal??'—')} ${String(session.draft.declaration.invoiceCurrency??'')}`.trim()}/><span className="muted">сумма граф 42</span></div>
          {/* Graph 23 is a part of the 22/23 card (DT-22-23 §8): the rate of the currency of graph 22. */}
          <div id="graph-23" className="graph-subrow rate-part" data-graph-part="23"><span className="graph-subrow-label">Курс</span><GraphRateEditor session={session} busy={busy} loading={props.ratesLoading} error={props.ratesError} onManual={props.onManualRate}/></div></>:controls(item,goods)}
        {text&&!(g.id==='14'&&mirrored(item)&&!otherPerson.includes(g.id))&&<GraphTextEditor key={item.address} item={item} graph={g} session={session} registry={registry} busy={busy} hint={item.hint??editor?.hint??undefined} onChange={props.onChange} showValidationErrors={showValidationErrors} titleId={titleId} suggestions={g.id==='29'?customsOffices:undefined}/>}
        {(g.id==='8'||g.id==='9')&&<SameAs14Note item={item}/>}
        {g.id==='6'&&<p className="graph-hint">0 — для груза навалом, насыпью или наливом</p>}
        {item.kind==='readonly'&&!['15','16','17'].includes(g.id)&&<><input className="graph-readonly" aria-labelledby={titleId} readOnly value={item.value??'не удалось заполнить автоматически'}/><div className="compact-meta"><span>Заполняет система</span></div></>}
        {g.id==='33'&&goods&&<>{goods._tariff&&<SourcePopover label="Ставка и единицы ТН ВЭД"><TariffInfo row={goods}/></SourcePopover>}</>}
        {g.id==='41'&&goods?.additionalUnitRequired===false&&<p className="graph-state">Дополнительная единица не требуется.</p>}
      </>}
    </GraphCard>;
    return [card];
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
  return <div className="review-page" data-tab={tab}><h2 className="visually-hidden">Проверьте данные декларации</h2>{modal}
    {(error||(!mappingError&&(props.errors.length>0||!!session.error)))&&<Notification kind="error" id={`review|${error||props.errors.join(' ')||session.error?.message}`}>{error||props.errors.join(' ')||session.error?.message}</Notification>}
    {mappingError&&<Notification kind="error" className="mapping-failure" id={`mapping|${mappingError.code}|${mappingError.message}`}><div><strong>{mappingStopped?'Сопоставление документов остановилось.':'Сопоставление завершилось с ошибками.'}</strong> {mappingError.message}<p>Распознанный текст сохранён; повторная загрузка документов не нужна.</p>{terminalMappingFailures.length>0&&<><p>Обработано окон: {session.mappingWindowProgress?.completed??'—'}; вызовов AI: {session.mappingWindowProgress?.calls??'—'}; исправлений: {session.mappingWindowProgress?.repairs??'—'}; окон с ошибками: {terminalMappingFailures.length}.</p><details className="mapping-failure-details"><summary>Причины по окнам ({terminalMappingFailures.length})</summary><ul>{terminalMappingFailures.map((failure,index)=><li key={`${failure.window??index}-${failure.code}`}>Окно {failure.window===undefined?index+1:failure.window+1}: {failure.code}{mappingFailureReason(failure)?` — ${mappingFailureReason(failure)}`:''}</li>)}</ul></details></>}{mappingError.details?.transportCode&&<p>Сетевой сбой: {transportFailureLabels[mappingError.details.transportCode]}{mappingError.details.transportErrno!==undefined?` (код cURL ${mappingError.details.transportErrno})`:''}{mappingError.details.transportElapsedMs!==undefined?`; прошло ${mappingError.details.transportElapsedMs} мс`:''}{mappingError.details.transportConnectMs!==undefined?`; соединение ${mappingError.details.transportConnectMs} мс`:''}.</p>}{mappingError.details?.providerStatus!==undefined&&<p>Ответ Mistral: HTTP {mappingError.details.providerStatus}{mappingError.details.providerCode?`, код ${mappingError.details.providerCode}`:''}{mappingError.details.providerType?`, ${mappingError.details.providerType}`:''}{mappingError.details.mappingModel?` · модель ${mappingError.details.mappingModel}`:''}.</p>}{mappingError.details?.providerParam&&<p>Параметр: {mappingError.details.providerParam}.</p>}{mappingError.details?.providerMessage&&<p>Причина Mistral: {mappingError.details.providerMessage}</p>}{mappingError.details?.requestBytes!==undefined&&<p>Размер запроса: {mappingError.details.requestBytes.toLocaleString('ru-RU')} байт{mappingError.details.effectiveContextBytes!==undefined?`; лимит окна ${mappingError.details.effectiveContextBytes.toLocaleString('ru-RU')} байт`:''}{mappingError.details.windowIndex!==undefined?`; окно ${mappingError.details.windowIndex+1}`:''}.</p>}{mappingError.details?.fallbackCount!==undefined&&<p>Уменьшений размера окна: {mappingError.details.fallbackCount}/3.</p>}{mappingError.details?.measuredBytes!==undefined&&mappingError.details.limitBytes!==undefined&&<p>Размер запроса: {mappingError.details.measuredBytes.toLocaleString('ru-RU')} байт; лимит: {mappingError.details.limitBytes.toLocaleString('ru-RU')} байт.</p>}{mappingError.details?.requiredWindows!==undefined&&mappingError.details.limitWindows!==undefined&&<p>Нужно окон: {mappingError.details.requiredWindows}; доступно: {mappingError.details.limitWindows}.</p>}</div>{mappingError.code!=='MAPPING_OCR_CACHE_REQUIRED'&&<button className="secondary" disabled={busy||mappingRunning} onClick={props.onRetryMapping}>Повторить сопоставление</button>}</Notification>}
    {mappingRunning&&<Notification kind="info" className="mapping-progress" id="mapping-progress">{(session.mappingWindowProgress?.contextFallbacks??0)>0?`Продолжаем сопоставление меньшими окнами (${session.mappingWindowProgress?.contextFallbacks}/3, лимит ${session.mappingWindowProgress?.effectiveContextBytes?.toLocaleString('ru-RU')} байт)…`:'Сопоставляем распознанные документы…'} Обработано окон: {session.mappingWindowProgress?.completed??0}.</Notification>}
    {session.migrationNotices?.map(notice=><Notification kind="info" className="compact-migration" key={notice.id} id={`migration|${notice.id}`}><details><summary>{notice.message}</summary>{notice.changes.map(c=><p key={c.address}>{c.address}: {String(c.previous??'—')} → {String(c.current??'не определено')}</p>)}</details></Notification>)}
    {session.documents.some(d=>d.status==='error')&&<Notification kind="warning" id="documents-not-recognized">Часть документов не распознана. Заполните оставшиеся графы вручную или повторите эти файлы на странице документов.</Notification>}
    {showValidationErrors&&<ValidationNotifications issues={tabErrors} session={session} registry={registry}/>}
    {tab==='parties'&&TAB_BLOCKS.parties.map(b=>block(b.title,b.graphs.flatMap(id=>graph(id)??[])))}
    {tab==='transport'&&TAB_BLOCKS.transport.map(b=>block(b.title,b.graphs.flatMap(id=>graph(id)??[])))}
    {tab==='goods'&&<div className="goods-blocks">
      <div className="goods-toolbar"><span className="muted">Товаров: {session.draft.goods.length}</span><button type="button" className="primary" disabled={busy} onClick={()=>void entity({scope:'goods',action:'add'})}>+ Добавить товар</button></div>
      {grossProposal&&<Notification kind="warning" className="gross-distribution" id={`gross|${grossProposal.message}`}><span>{grossProposal.message}</span><button type="button" className="secondary" disabled={busy} onClick={()=>void entity({scope:'goods',action:'distribute-gross'})}>Распределить</button></Notification>}
      {session.draft.goods.map((goods,index)=><article className="goods-block" key={goods.id} id={`goods-block-${goods.id}`} aria-label={`Товар ${index+1}`}>
        <header className="goods-head"><b>Товар {index+1}</b><span className="goods-head-description">{String(goods.description??'Без описания')}</span><span className="goods-head-code">{goods.commodityCode?`ТН ВЭД ${String(goods.commodityCode)}`:'код не указан'}</span>
          <button type="button" className="icon-button" disabled={busy||session.draft.goods.length<2} aria-label={`Удалить товар ${index+1}`} onClick={()=>void (async()=>{if(await confirm({title:`Удалить товар ${index+1}?`,body:'Графы этого товара будут удалены.',confirm:'Удалить',danger:true}))void entity({scope:'goods',action:'remove',id:goods.id});})()}>×</button></header>
        {GOODS_GRAPHS.flatMap(id=>graph(id,goods,index)??[])}
        <GoodsParameters session={session} registry={registry} busy={busy} goods={goods} showValidationErrors={showValidationErrors} onChange={props.onChange}/>
      </article>)}
    </div>}
    {tab==='costs'&&<>
      {TAB_BLOCKS.costs.map(b=>block(b.title,b.graphs.flatMap(id=>graph(id)??[])))}
      {block('Таможенная стоимость',<><CostsTable session={session} registry={registry} busy={busy} showValidationErrors={showValidationErrors} onChange={props.onChange} onEntity={entity}/><DeclarationParameters session={session} registry={registry} busy={busy} showValidationErrors={showValidationErrors} onChange={props.onChange}/></>,<button type="button" className="secondary" disabled={busy} onClick={()=>void entity({scope:'cost',action:'add'})}>+ Добавить расход</button>)}
      {block('Уплата',<PaymentsBlock onQuestion={props.onQuestion} session={session} registry={registry} busy={busy} showValidationErrors={showValidationErrors} onChange={props.onChange} onEntity={entity}/>)}
    </>}
    <div className="review-footer"><div>{tabErrors.length>0&&<><strong>{blockingCount>0?`Ошибок на вкладке: ${blockingCount}`:''}{blockingCount>0&&warningCount>0?' · ':''}{warningCount>0?`предупреждений: ${warningCount}`:''}</strong>{firstIssue&&<button className="text-button" onClick={()=>focusReviewIssue(firstIssue,session,registry)}>{firstIssue.severity==='warning'?'Перейти к первому предупреждению':'Перейти к первой ошибке'}</button>}</>}</div>
      <div className="footer-buttons"><button className="secondary" disabled={busy} onClick={()=>props.onTab(previous)}>← {label(previous)}</button>
        {next?<button className="primary" disabled={busy} onClick={()=>props.onTab(next)}>Далее: {label(next)} →</button>:<button className="primary" disabled={busy||props.ratesLoading||!validation.valid} onClick={props.onCalculate}>К расчёту</button>}</div></div>
  </div>;
}

/** Graph 14 repeats graph 8 while it has no own text (backend mirror). */
const mirrored=(item:CompactGraphValue)=>item.mirrorOf==='8';

/**
 * Graphs 8 and 9 equal to graph 14 are printed and exported as «см. графу 14 ДТ» (Решение № 257, DT-08, DT-09).
 * The mark follows the data: it is set while all the data equal graph 14 and disappears once they differ.
 */
function SameAs14Note({item}:{item:CompactGraphValue}) {
  const same=item.sameAs14===true;
  return <p className={`graph-same-14${same?'':' muted'}`} title={same?undefined:'Сведения графы отличаются от графы 14'}><input type="checkbox" checked={same} disabled readOnly aria-label={`Графа ${item.graphId}: совпадает с декларантом (графа 14)`}/> Совпадает с декларантом (графа 14){same?' — в печати и XML: «см. графу 14 ДТ»':''}</p>;
}

/** Graph 14: the same person as the consignee of graph 8 (the graph repeats it) or another person typed in the graph. */
function SameAsChoice({item,busy,onChange,other,onOther}:{item:CompactGraphValue;busy:boolean;onChange:(c:FieldChange)=>Promise<void>;other:boolean;onOther:(value:boolean)=>void}) {
  const [error,setError]=useState('');const same=mirrored(item)&&!other;
  async function choose(value:string){setError('');if(value==='other'){onOther(true);return;}onOther(false);if(mirrored(item))return;try{await onChange({fieldId:'graph.text',graphId:item.graphId,entityId:null,mirror:true});}catch(e){setError((e as Error).message);}}
  return <div className="same-as-choice"><select aria-label={`Графа ${item.graphId}: лицо`} value={same?'same':'other'} disabled={busy} onChange={e=>void choose(e.target.value)}><option value="same">Совпадает с получателем (графа 8)</option><option value="other">Другое лицо</option></select>
    {same&&<p className="graph-mirror-value">{item.value??'Графа 8 ещё не заполнена'}</p>}{error&&<Notification kind="error" id={`graph14|${error}`}>{error}</Notification>}</div>;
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

/** Graph 41: another unit allowed by the TN VED code is chosen in the source window, without extra captions. */
/** Graph 41 unit inside the pencil editor: the choice joins the editor set and is saved with «Сохранить». */
function UnitChoice({item,goods,busy}:{item:CompactGraphValue;goods:Entity;busy:boolean}) {
  const buffer=useGraphEditorBuffer();
  if(item.choices.length===0)return null;
  const address=`goods/${goods.id}/additionalUnit`;const chosen=buffer?.value(address);
  const rows:SourceRow[]=[{key:'current',document:chosen?'Выбранная единица':'Текущая единица',value:chosen?String(item.choices.find(c=>c.unit===chosen.value)?.label??chosen.value):(item.value??'').replace(/^[^/]*\//,''),current:true},...item.choices.map(choice=>({key:choice.id,document:'Допустимая единица ТН ВЭД',value:choice.label??choice.value,current:false,onPick:()=>buffer?.put(address,{fieldId:'goods.additionalUnit',entityId:goods.id,value:choice.unit??''},choice.unit??'')}))];
  return <div className="unit-choice"><SourceButton rows={rows} disabled={busy} label="Другая единица графы 41"/></div>;
}
