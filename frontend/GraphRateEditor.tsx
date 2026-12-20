import {useEffect,useState} from 'react';
import type {CompactGraphValue,FieldChange,Session} from './types';
import {displayDate,formatRate,neededCurrencies,perUnit} from './rates';
import {GraphEditor} from './GraphBlocks';
import {Notification,focusElement} from './Notification';

/**
 * Graph 23 (DT-22-23): the NBK rate of the declaration date is used without a confirmation and is read-only.
 * Only when the source failed for a currency the rate is typed by hand, together with a reason.
 */
export function GraphRateEditor({session,busy,loading,error,onManual}:{session:Session;busy:boolean;loading:boolean;error:string;onManual:(currency:string,value:string,reason:string)=>Promise<void>}) {
  const rows=neededCurrencies(session.draft);const [values,setValues]=useState<Record<string,string>>({});const [reasons,setReasons]=useState<Record<string,string>>({});const [saveErrors,setSaveErrors]=useState<Record<string,string>>({});
  const quoteOf=(currency:string)=>session.draft.rates.find(rate=>String(rate.currency).toUpperCase()===currency);
  const statusOf=(currency:string)=>{const quote=quoteOf(currency);return quote?session.draft.fieldStates[`rate/${quote.id}/value`]?.status:undefined;};
  useEffect(()=>{const next:Record<string,string>={};const why:Record<string,string>={};for(const currency of rows){const quote=quoteOf(currency);next[currency]=perUnit(quote?.value,quote?.nominal);why[currency]=typeof quote?.manualReason==='string'?quote.manualReason:'';}setValues(next);setReasons(why);},[session.dataRevision,rows.join(',')]);
  const allOfficial=rows.length>0&&rows.every(currency=>statusOf(currency)==='nbk');
  const officialDate=allOfficial?displayDate(quoteOf(rows[0])?.date):'';
  async function save(currency:string){
    const quote=quoteOf(currency);const value=(values[currency]??'').trim();const reason=(reasons[currency]??'').trim();
    if(!value)return;
    if(value===perUnit(quote?.value,quote?.nominal)&&reason===(typeof quote?.manualReason==='string'?quote.manualReason:''))return;
    if(!reason){setSaveErrors(current=>({...current,[currency]:'Укажите обоснование ручного курса.'}));return;}
    try{await onManual(currency,value,reason);setSaveErrors(current=>({...current,[currency]:''}));}catch(cause){setSaveErrors(current=>({...current,[currency]:(cause as Error).message||'Не удалось сохранить курс.'}));}
  }
  return <div className="graph-rates" aria-label="Курсы валют за одну единицу">{session.draft.declaration.invoiceCurrency==='KZT'&&<span className="graph-rate-row"><span>1 KZT = 1 KZT</span><small>Задано правилом</small></span>}{rows.map(currency=>{
    const status=statusOf(currency);const official=status==='nbk';const manual=status==='manual';
    const note=manual?'Введено вручную при сбое НБРК':official?(allOfficial?'':'НБРК'):'Курс НБРК не получен — введите вручную с обоснованием';
    return <div className={`graph-rate-row${manual?' is-manual':''}`} key={currency}>
      <label><span>1 {currency} = <input aria-label={`Курс ${currency} к KZT`} value={values[currency]??''} readOnly={official} disabled={busy||loading} inputMode="decimal" onChange={event=>{setSaveErrors(current=>({...current,[currency]:''}));setValues(current=>({...current,[currency]:event.target.value}));}} onBlur={()=>{if(!official&&(reasons[currency]??'').trim())void save(currency);}}/> KZT</span></label>
      {note&&<small>{note}</small>}
      {!official&&<label className="graph-rate-reason"><span>Обоснование</span><input id={`rate-reason-${currency}`} aria-label={`Обоснование курса ${currency}`} aria-invalid={!!saveErrors[currency]} value={reasons[currency]??''} disabled={busy||loading} maxLength={500} placeholder="Почему курс НБРК не получен" onChange={event=>{setSaveErrors(current=>({...current,[currency]:''}));setReasons(current=>({...current,[currency]:event.target.value}));}} onBlur={()=>void save(currency)}/></label>}
      {saveErrors[currency]&&<Notification kind="error" id={`rate-${currency}|${saveErrors[currency]}`} onOpen={()=>focusElement(official?'':`rate-reason-${currency}`)}><b>Графа 23, курс {currency}. </b>{saveErrors[currency]}</Notification>}
    </div>;
  })}{allOfficial&&<small className="graph-rate-source">{officialDate?`НБРК на ${officialDate}`:'НБРК'}</small>}{loading&&<p className="muted">Получаем курсы НБРК…</p>}{error&&<Notification kind="error" id={`rates|${error}`}><b>Курсы НБРК. </b>{error}</Notification>}</div>;
}

type Input=CompactGraphValue['inputs'][number];

/**
 * Graphs 22 and 23 (DT-22-23 §8): the card shows the currency, the invoice total and the rates as text;
 * the pencil opens the separate fields — currency, total (sum of graphs 42) and the rate of each needed currency.
 * The panel is open from the start when a rate is missing, so that it can be typed by hand.
 */
export function CurrencyRateGraph({item,inputs,render,session,busy,loading,error,onManual,onSave}:{item:CompactGraphValue;inputs:Input[];render:(input:Input)=>React.ReactNode;session:Session;busy:boolean;loading:boolean;error:string;onManual:(currency:string,value:string,reason:string)=>Promise<void>;onSave:(changes:FieldChange[])=>Promise<void>}) {
  const declaration=session.draft.declaration;const currency=String(declaration.invoiceCurrency??'').trim();
  const total=`${String(declaration.invoiceTotal??'—')} ${currency}`.trim();
  const rates=neededCurrencies(session.draft).map(code=>{const quote=session.draft.rates.find(rate=>String(rate.currency).toUpperCase()===code);
    return {code,value:formatRate(perUnit(quote?.value,quote?.nominal)),manual:!!quote&&session.draft.fieldStates[`rate/${quote.id}/value`]?.status==='manual',date:displayDate(quote?.date)};});
  const missing=rates.some(rate=>rate.value==='');const date=rates.find(rate=>rate.date)?.date??'';
  const summary=<>
    <span className="graph-summary-line"><b>{currency||'Валюта не выбрана'}</b><span>сумма по счёту {total}</span></span>
    <span className="graph-summary-line" data-graph-part="23">{rates.length===0?<span>1 KZT = 1 KZT</span>:rates.map(rate=><span key={rate.code} className={rate.value===''?'is-missing':rate.manual?'is-manual':''}>{rate.value===''?`${rate.code} — нет курса`:`${rate.code} ${rate.value}${rate.manual?' (вручную)':''}`}</span>)}
      {rates.length>0&&!missing&&<small>KZT{rates.every(rate=>!rate.manual)?`, НБРК${date?` на ${date}`:''}`:date?`, на ${date}`:""}</small>}{loading&&<small>получаем курсы НБРК…</small>}</span>
  </>;
  return <div id="graph-23" className="rate-part currency-rate-graph">
    <GraphEditor label="Графы 22 и 23" editLabel="графы 22 и 23" value={null} summary={summary} busy={busy} onSave={onSave} initialOpen={(missing&&!loading)||!currency}>
      <div className="compact-controls">{inputs.map(render)}</div>
      <div className="graph-subrow"><span className="graph-subrow-label">Сумма по счёту</span><input className="graph-readonly" readOnly aria-label="Общая сумма по счёту" value={total}/><span className="muted">сумма граф 42</span></div>
      <div className="graph-subrow"><span className="graph-subrow-label">Курс</span><GraphRateEditor session={session} busy={busy} loading={loading} error="" onManual={onManual}/></div>
    </GraphEditor>
    {error&&<Notification kind="error" id={`rates-summary|${error}`}><b>Курсы НБРК. </b>{error}</Notification>}
  </div>;
}
