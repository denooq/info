import {useEffect,useRef} from 'react';
import {TariffInfo} from './TariffInfo';
import {RateLine} from './RateLine';
import {SourcePopover} from './SourcePopover';
import type {Session} from './types';

export type Calculation={dataRevision:number;ruleHash?:string;hash:string;goodsCount:number;sheetCount:number;packageCount:number;items:Record<string,unknown>[];totals:Record<string,string>;costs:{id:string;kind:string;converted:string;effective:string;allocations:Record<string,string>}[];actualPaid:Record<string,string>;graphB:Record<string,string>;consistent:boolean;proposals:Record<string,{value:string;calculated:string;matches:boolean}>};
const labels:Record<string,string>={nationalInvoiceValue:'Цена по инвойсу, KZT',indirectValue:'Косвенные платежи, KZT',basisValue:'Основа стоимости, KZT',additionValue:'Начисления, KZT',deductionValue:'Вычеты, KZT',customsValue:'Таможенная стоимость, KZT',customsValueUsd:'Таможенная стоимость, USD',statisticalValue:'Статистическая стоимость, USD',fee:'Таможенный сбор 1010, KZT',duty:'Пошлина 2010, KZT',vatBase:'База НДС, KZT',vat:'НДС 5060, KZT',accruedTotal:'Всего начислено, KZT',invoiceTotal:'По инвойсу'};
type Props={session:Session;busy:boolean;errors:string[];onRecalculate:()=>void};
type Payment={code:string;base:string;rate:string|null;amount:string};

const PAYMENT_CODES:{code:string;total:string;label:string}[]=[{code:'1010',total:'fee',label:'Таможенный сбор'},{code:'2010',total:'duty',label:'Ввозная таможенная пошлина'},{code:'5060',total:'vat',label:'НДС'}];
const cents=(value:unknown)=>Math.round(Number(String(value??'0').replace(',','.'))*100)||0;
/** "25950.00" -> "25 950,00" */
export const money=(value:unknown)=>(cents(value)/100).toLocaleString('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});

/**
 * Tab "Расчёт и печать": the amount payable with the PDF download on top, read-only calculation blocks, the payment
 * reconciliation of graph B and the printed form at the bottom. Inputs live on the data tabs; a stale result is
 * recalculated once on opening.
 */
export function CalculationPage({session,busy,errors,onRecalculate}:Props) {
  const calc=session.calculation as Calculation|null;const rules=session.draft.statutoryRules;
  const current=!!calc&&calc.dataRevision===session.dataRevision&&calc.ruleHash===rules?.hash;
  const attempted=useRef<number|null>(null);
  useEffect(()=>{if(!current&&!busy&&attempted.current!==session.dataRevision){attempted.current=session.dataRevision;onRecalculate();}},[current,busy,session.dataRevision]);
  const goodsNo=(id:string)=>session.draft.goods.findIndex(g=>g.id===id)+1;
  const url=current&&calc?.consistent?`/api/print/declaration?v=${session.dataRevision}-${calc.hash.slice(0,12)}`:null;
  const payable=calc?(calc.totals.accruedTotal??String((cents(calc.totals.fee)+cents(calc.totals.duty)+cents(calc.totals.vat))/100)):null;
  const factsDeclared=session.draft.declaration.paymentFactsAvailable===true;
  return <div className="calculation-page"><h1 className="visually-hidden">Расчёт декларации</h1>
    {current&&calc&&<section className="payable-banner" aria-label="Всего начислено к уплате"><div><span>Всего начислено к уплате</span><strong>{money(payable)} KZT</strong></div>{url&&<a className="button primary" href={url} download="declaration-project.pdf">Скачать PDF</a>}</section>}
    {errors.length>0&&<div className="notice error" role="alert"><p>{errors.join(' ')}</p><p>Исправьте данные на вкладках проверки.</p></div>}
    {!current&&errors.length===0&&<p className="loading" role="status">Выполняем расчёт…</p>}
    {rules&&<section className="form-section info-block statutory-summary" id="section-statutory"><h2>Нормативные ставки</h2><dl><dt>Расчётная дата</dt><dd>{rules.date}</dd><dt>МРП</dt><dd>{rules.fee===null?'Нет правила на эту дату':`${rules.mrp} KZT`}</dd><dt>Таможенный сбор на декларацию</dt><dd>{rules.fee===null?'Не определён':`${rules.feeMultiplier} МРП = ${rules.fee} KZT`}</dd><dt>База НДС</dt><dd>Таможенная стоимость + пошлина + доля сбора</dd></dl><p className="muted">{rules.coverage}</p><SourcePopover label="Источники и период действия">{Object.entries(rules.sources).map(([kind,url])=><span key={kind}><a href={url} target="_blank" rel="noreferrer">{{mrp:'МРП',fee:'Таможенный сбор',vat:'Ставка НДС',vatBasis:'База НДС'}[kind]??kind}</a></span>)}<span>{rules.effectiveFrom} — {rules.effectiveTo}; проверено {rules.verifiedOn}; {rules.version}</span></SourcePopover></section>}
    <RateLine session={session}/>
    {current&&calc&&<>
      <section className="form-section info-block calculation-summary"><span>Товаров <strong>{calc.goodsCount}</strong></span><span>Листов ДТ <strong>{calc.sheetCount}</strong></span><span>Грузовых мест <strong>{calc.packageCount}</strong></span></section>
      {calc.items.map((item,i)=>{const row=session.draft.goods.find(g=>g.id===item.id);const payments=(Array.isArray(item.payments)?item.payments:[]) as Payment[];const duty=payments.find(p=>p.code==='2010');const vat=payments.find(p=>p.code==='5060');
        return <section className="form-section info-block" id={`calculation-goods-${String(item.id)}`} key={String(item.id)}><h2>{[`Товар ${i+1}`,row?.description?String(row.description):null,row?.commodityCode?String(row.commodityCode):null].filter(Boolean).join(' · ')}</h2>
        {row&&<TariffInfo row={row}/>}
        <p className="statutory-vat">НДС: {rules?.goods[String(item.id)]?.vatRate?`${rules.goods[String(item.id)].vatRate}%`:'не определён'}</p>
        <p className="formula-note">Стоимость = цена по курсу + косвенные платежи + начисления − вычеты. Пошлина: {String(item.dutyFormulaText??'')}. НДС = (стоимость + пошлина + сбор) × ставка / 100.</p>
        {duty&&duty.rate!==null&&/^[\d.]+$/.test(duty.rate)&&<p className="calculation-line">Пошлина 2010: {duty.rate} % от {money(duty.base)} = {money(duty.amount)} KZT</p>}
        {vat&&vat.rate!==null&&<p className="calculation-line">НДС 5060: {vat.rate} % от {money(vat.base)} = {money(vat.amount)} KZT</p>}
        {Array.isArray(item.dutyTrace)&&<details className="tariff-trace"><summary>Компоненты пошлины в KZT</summary>{(item.dutyTrace as Record<string,string>[]).map((part,index)=><p key={index}>{part.kind}: {part.amount} KZT</p>)}</details>}
        <dl className="result-list">{Object.entries(labels).filter(([key])=>key in item).map(([key,label])=><div className="result-row" key={key}><dt>{label}</dt><dd>{String(item[key])}</dd></div>)}</dl>
      </section>;})}
      {calc.costs.length>0&&<section className="form-section info-block"><h2>Распределение расходов</h2>{calc.costs.map(c=><div className="cost-result" key={c.id}><strong>{c.kind}: {c.converted} KZT</strong><p>Включено: {c.effective} KZT</p>{Object.entries(c.allocations).map(([id,value])=><p key={id}>Товар {goodsNo(id)}: {value} KZT</p>)}</div>)}</section>}
      <section className="form-section info-block"><h2>Итоги</h2><dl className="result-list">{Object.entries(calc.totals).map(([key,value])=><div className="total-row" key={key}><dt>{labels[key]??key}</dt><dd><strong>{value}</strong></dd></div>)}</dl></section>
      <section className="form-section info-block payment-reconciliation" id="section-graph-b"><h2>Уплата · графа B</h2>
        {!factsDeclared?<p className="muted">Уплата не заявлена. Графа B печатной формы останется пустой; сведения об уплате вводятся на вкладке «Стоимость и платежи».</p>
        :<table className="reconciliation-table"><thead><tr><th>Код</th><th>Платёж</th><th>Начислено, KZT</th><th>Уплачено, KZT</th><th>Сверка</th></tr></thead><tbody>
          {PAYMENT_CODES.filter(p=>cents(calc.totals[p.total])>0||cents(calc.actualPaid?.[p.code])>0).map(p=>{const accrued=cents(calc.totals[p.total]);const paid=cents(calc.actualPaid?.[p.code]);const shortfall=accrued-paid;
            return <tr key={p.code} className={shortfall>0?'underpaid':''} data-code={p.code}><td>{p.code}</td><td>{p.label}</td><td>{money(accrued/100)}</td><td>{money(paid/100)}</td><td>{shortfall>0?`недоплата ${money(shortfall/100)}`:shortfall<0?`переплата ${money(-shortfall/100)}`:'уплачено полностью'}</td></tr>;})}
        </tbody></table>}
      </section>
      <section className="form-section info-block print-form" id="section-print"><div className="print-thumb" aria-hidden="true"><span/><span/><span/><span/></div>
        <div className="print-form-info"><h2>Печатная форма ДТ · проект</h2><p>Основной лист{calc.sheetCount>1?` и добавочных листов: ${calc.sheetCount-1}`:''}; товаров: {calc.goodsCount}. Строится из текущих граф и расчёта; XML и отправка не формируются.</p>
          {url?<a className="button secondary" href={url} target="_blank" rel="noopener">Предпросмотр</a>:<p className="muted">Печатная форма доступна после согласованного расчёта.</p>}</div>
      </section>
    </>}
  </div>;
}
