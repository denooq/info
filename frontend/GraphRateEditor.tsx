import {useEffect,useState} from 'react';
import type {Session} from './types';
import {displayDate,neededCurrencies,perUnit} from './rates';

export function GraphRateEditor({session,busy,loading,error,onManual}:{session:Session;busy:boolean;loading:boolean;error:string;onManual:(currency:string,value:string)=>Promise<void>}) {
  const rows=neededCurrencies(session.draft);const [values,setValues]=useState<Record<string,string>>({});const [saveErrors,setSaveErrors]=useState<Record<string,string>>({});
  useEffect(()=>{const next:Record<string,string>={};for(const currency of rows){const quote=session.draft.rates.find(rate=>String(rate.currency).toUpperCase()===currency);next[currency]=perUnit(quote?.value,quote?.nominal);}setValues(next);},[session.dataRevision,rows.join(',')]);
  const quoteOf=(currency:string)=>session.draft.rates.find(rate=>String(rate.currency).toUpperCase()===currency);
  const statusOf=(currency:string)=>{const quote=quoteOf(currency);return quote?session.draft.fieldStates[`rate/${quote.id}/value`]?.status:undefined;};
  const allOfficial=rows.length>0&&rows.every(currency=>statusOf(currency)==='nbk');
  const officialDate=allOfficial?displayDate(quoteOf(rows[0])?.date):'';
  return <div className="graph-rates" aria-label="Курсы валют за одну единицу">{session.draft.declaration.invoiceCurrency==='KZT'&&<span className="graph-rate-row"><span>1 KZT = 1 KZT</span><small>Задано правилом</small></span>}{rows.map(currency=>{
    const quote=quoteOf(currency);const status=statusOf(currency);const note=status==='manual'?'Введено вручную':status==='nbk'?(allOfficial?'':'НБК'):quote?.value?'':'Нет курса — введите вручную';
    return <label className={`graph-rate-row${status==='manual'?' is-manual':''}`} key={currency}><span>1 {currency} = <input aria-label={`Курс ${currency} к KZT`} value={values[currency]??''} disabled={busy||loading} inputMode="decimal" onChange={event=>{setSaveErrors(current=>({...current,[currency]:''}));setValues(current=>({...current,[currency]:event.target.value}));}} onBlur={async()=>{const value=(values[currency]??'').trim();if(!value||value===perUnit(quote?.value,quote?.nominal))return;try{await onManual(currency,value);setSaveErrors(current=>({...current,[currency]:''}));}catch(cause){setSaveErrors(current=>({...current,[currency]:(cause as Error).message||'Не удалось сохранить курс.'}));}}}/> KZT</span>{note&&<small>{note}</small>}{saveErrors[currency]&&<small className="field-error" role="alert">{saveErrors[currency]}</small>}</label>;
  })}{allOfficial&&<small className="graph-rate-source">{officialDate?`НБК на ${officialDate}`:'НБК'}</small>}{loading&&<p className="muted">Получаем курсы НБК…</p>}{error&&<p className="field-error" role="alert">{error}</p>}</div>;
}
