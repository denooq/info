import type {Session} from './types';

export function rateRequestKey(session:Session):string {
  const d=session.draft;const date=String(d.declaration.signatureDate || '');
  const currencies=['USD',d.declaration.invoiceCurrency,...d.costs.map(c=>c.currency),...d.goods.filter(g=>g.dutyFormula!=='advalorem').map(g=>g.dutyCurrency),...d.rates.map(r=>r.currency)];
  return `${date}|${[...new Set(currencies.filter(v=>typeof v==='string' && v.trim() && v!=='KZT').map(v=>String(v).trim().toUpperCase()))].sort().join(',')}`;
}
export function ratesComplete(session:Session):boolean {
  const [date,codes]=rateRequestKey(session).split('|');
  return !!date && codes.split(',').every(currency=>session.draft.rates.some(r=>r.currency===currency && r.date===date && r.value!==null && r.nominal!==null && r.source && r.confirmed===true));
}
