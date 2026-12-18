import type {Session} from './types';

type RateDraft=Pick<Session['draft'],'declaration'|'costs'|'goods'|'rates'>;

/** Rate of one currency unit in KZT: the bank quote divided by its nominal. */
export function perUnit(value:unknown,nominal:unknown):string {
  const amount=Number(value),units=Number(nominal);if(value===null||value===undefined||value===''||!Number.isFinite(amount)||!Number.isFinite(units)||units<=0)return '';
  return (amount/units).toFixed(10).replace(/0+$/,'').replace(/\.$/,'');
}

export function displayDate(value:unknown):string {
  const match=typeof value==='string'?/^(\d{4})-(\d{2})-(\d{2})/.exec(value):null;return match?`${match[3]}.${match[2]}.${match[1]}`:'';
}

/** Currencies the calculation needs: USD, the invoice currency, cost and specific-duty currencies (and saved quotes). */
export function neededCurrencies(draft:RateDraft):string[] {
  const values=['USD',draft.declaration.invoiceCurrency,...draft.costs.map(row=>row.currency),...draft.goods.filter(row=>row.dutyFormula!=='advalorem').map(row=>row.dutyCurrency),...draft.rates.map(row=>row.currency)];
  return [...new Set(values.filter((value):value is string=>typeof value==='string'&&value.trim()!==''&&value.toUpperCase()!=='KZT').map(value=>value.toUpperCase()))].sort();
}

/** "459" -> "459,00", "0.3432" -> "0,3432": at least two decimals, comma separator. */
export function formatRate(value:string):string {
  if(value==='')return '';const [whole,fraction='']=value.split('.');
  return `${whole},${fraction.padEnd(2,'0')}`;
}

export type RateLineItem={currency:string;value:string;date:string;manual:boolean};

/** Rates block of the calculation page: per needed currency the rate per unit, its date and source; an empty value when no complete quote exists for the declaration date. */
export function rateLine(draft:RateDraft,fieldStates:Record<string,{status?:string}|undefined>):{date:string;items:RateLineItem[]} {
  const date=String(draft.declaration.signatureDate||'');
  const items=neededCurrencies(draft).map(currency=>{
    const quote=draft.rates.find(rate=>String(rate.currency).toUpperCase()===currency&&rate.date===date&&rate.value!=null&&rate.value!==''&&!!rate.source);
    const value=quote?perUnit(quote.value,quote.nominal):'';
    return {currency,value:formatRate(value),date:quote?displayDate(quote.date):'',manual:!!quote&&(fieldStates[`rate/${quote.id}/value`]?.status==='manual'||quote.source==='manual')};
  });
  return {date:displayDate(date),items};
}

/** "USD — 459,00 KZT на 09.12.2026, НБРК". */
export function rateText(item:RateLineItem):string {
  return item.value===''?`${item.currency} — нет курса на дату декларации`:`${item.currency} — ${item.value} KZT на ${item.date}, ${item.manual?'вручную':'НБРК'}`;
}
