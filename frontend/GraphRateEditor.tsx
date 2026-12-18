import {useEffect,useState} from 'react';
import type {Session} from './types';
import {displayDate,neededCurrencies,perUnit} from './rates';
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
