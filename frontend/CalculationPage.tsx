import {useEffect,useRef,type ReactNode} from 'react';
import {rateLine} from './rates';
import {enumLabels} from './FieldRow';
import type {Session} from './types';
import {Notification} from './Notification';

export type Calculation={dataRevision:number;ruleHash?:string;hash:string;goodsCount:number;sheetCount:number;packageCount:number;items:Record<string,unknown>[];totals:Record<string,string>;costs:{id:string;kind:string;converted:string;effective:string;allocations:Record<string,string>}[];actualPaid:Record<string,string>;graphB:Record<string,string>;consistent:boolean;proposals:Record<string,{value:string;calculated:string;matches:boolean}>};
type Props={session:Session;busy:boolean;errors:string[];onRecalculate:()=>void};
type Payment={code:string;base:string;rate:string|null;amount:string};

const PAYMENT_CODES:{code:string;total:string;label:string}[]=[{code:'1010',total:'fee',label:'Таможенный сбор'},{code:'2010',total:'duty',label:'Пошлина'},{code:'5060',total:'vat',label:'НДС'}];
const BASIS:Record<string,string>={value:'по стоимости товаров',invoiceValue:'по стоимости товаров',netMass:'по массе нетто',grossMass:'по массе брутто',equal:'поровну',manual:'вручную'};
const cents=(value:unknown)=>Math.round(Number(String(value??'0').replace(',','.'))*100)||0;
/** "25950.00" -> "25 950,00" */
export const money=(value:unknown)=>(cents(value)/100).toLocaleString('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});
/** "2026-12-11" -> "11.12.2026" */
export const date=(value:unknown)=>{const match=typeof value==='string'?/^(\d{4})-(\d{2})-(\d{2})/.exec(value):null;return match?`${match[3]}.${match[2]}.${match[1]}`:String(value??'');};
/** "6.5" -> "6,5" */
const rate=(value:string)=>value.replace('.',',');
/** "3702319100" -> "3702 31 910 0" */
const tnved=(code:string)=>/^\d{10}$/.test(code)?`${code.slice(0,4)} ${code.slice(4,6)} ${code.slice(6,9)} ${code.slice(9)}`:code;
/** Engine formula "sum(4.5% от таможенной стоимости; 0.02 EUR за 1 кг)" in plain words. */
const dutyFormula=(text:string)=>{
  const inner=/^(sum|max|min)\((.*)\)$/.exec(text);const plain=(part:string)=>part.replace(/(\d)\.(\d)/g,'$1,$2').replace(/(\d)%/g,'$1 %');
  if(!inner)return plain(text);const parts=inner[2].split('; ').map(plain);
  return inner[1]==='sum'?parts.join(' + '):`${inner[1]==='max'?'наибольшее':'наименьшее'} из: ${parts.join('; ')}`;
};

/** Graph 47 of one goods item (DT-47 §2, UI-09): kind, basis, rate, sum and the payment feature, as in print. */
function PaymentsTable({payments,feeMultiplier}:{payments:Payment[];feeMultiplier:string|null}) {
  if(payments.length===0)return null;
  return <table className="pt2 results-47" aria-label="Графа 47 · исчисление платежей"><thead><tr><th>Вид</th><th className="n">Основа начисления</th><th>Ставка</th><th className="n">Сумма, KZT</th><th>СП</th></tr></thead><tbody>
    {payments.map(p=>{const fee=p.code==='1010';return <tr key={p.code} data-code={p.code}><td>{p.code}</td><td className="n">{money(fee?p.amount:p.base)}</td><td>{fee?(feeMultiplier?`${feeMultiplier} МРП`:''):p.rate===null?'':`${rate(p.rate.replace(/\.0+$|(\.\d*?)0+$/,'$1'))} %`}</td><td className="n">{money(p.amount)}</td><td>ИУ</td></tr>;})}
  </tbody></table>;
}

/** Block of the calculation tab: grey head with the title, then "label | value" rows. */
function InfoBlock({title,id,children}:{title:string;id?:string;children:ReactNode}) {
  return <section className="ib" id={id} aria-label={title}><div className="ib-head"><h2>{title}</h2></div><div className="ib-body">{children}</div></section>;
}
function KV({label,children}:{label:ReactNode;children:ReactNode}) {
  return <div className="kv"><span>{label}</span><span>{children}</span></div>;
}

/**
 * Tab "Расчёт и печать" laid out as the agreed mockup: the amount payable with the PDF link (opens in a new tab),
 * read-only blocks (statutory rates, currency rates, goods, cost allocation, totals) and the payment reconciliation
 * of graph B. Inputs live on the data tabs; a stale result is recalculated once on opening.
 */
export function CalculationPage({session,busy,errors,onRecalculate}:Props) {
  const calc=session.calculation as Calculation|null;const rules=session.draft.statutoryRules;const draft=session.draft;
  const current=!!calc&&calc.dataRevision===session.dataRevision&&calc.ruleHash===rules?.hash;
  const attempted=useRef<number|null>(null);
  useEffect(()=>{if(!current&&!busy&&attempted.current!==session.dataRevision){attempted.current=session.dataRevision;onRecalculate();}},[current,busy,session.dataRevision]);
  const goodsNo=(id:string)=>draft.goods.findIndex(g=>g.id===id)+1;
  const url=current&&calc?.consistent?`/api/print/declaration?v=${session.dataRevision}-${calc.hash.slice(0,12)}`:null;
  const payable=calc?(calc.totals.accruedTotal??String((cents(calc.totals.fee)+cents(calc.totals.duty)+cents(calc.totals.vat))/100)):null;
  const factsDeclared=draft.declaration.paymentFactsAvailable===true;
  const rates=rateLine(draft,draft.fieldStates).items;
  const currency=String(draft.declaration.invoiceCurrency||'').toUpperCase();
  const invoiceRate=rates.find(r=>r.currency===currency)?.value??'';
  return <div className="calculation-page"><h2 className="visually-hidden">Расчёт декларации</h2>
    {current&&calc&&<section className="total payable-banner" aria-label="Всего начислено к уплате"><span>Всего начислено к уплате</span><div className="total-amount"><b>{money(payable)} KZT</b>{url&&<a className="button primary" href={url} target="_blank" rel="noopener"><span aria-hidden="true">⬇ </span>Скачать PDF</a>}</div></section>}
    {errors.length>0&&<Notification kind="error" id={`calculation|${errors.join(' ')}`}><p>{errors.join(' ')}</p><p>Исправьте данные на вкладках проверки.</p></Notification>}
    {!current&&errors.length===0&&<p className="loading" role="status">Выполняем расчёт…</p>}
    {rules&&<InfoBlock title="Нормативные ставки" id="section-statutory">
      <KV label="Дата декларации">{date(rules.date)}</KV>
      <KV label="МРП">{rules.fee===null?'Нет правила на эту дату':`${Number(rules.mrp).toLocaleString('ru-RU')} KZT`}</KV>
      <KV label="Таможенный сбор">{rules.fee===null?'Не определён':`${rules.feeMultiplier} МРП = ${money(rules.fee)} KZT`}</KV>
      <KV label="База НДС">Таможенная стоимость + пошлина + сбор</KV>
    </InfoBlock>}
    <InfoBlock title="Курсы валют" id="section-rate">
      {rates.map(item=><KV key={item.currency} label={item.currency}>{item.value===''?'нет курса на дату декларации':<><b>{item.value} KZT</b> на {item.date}, {item.manual?'вручную':'НБРК'}</>}</KV>)}
    </InfoBlock>
    {current&&calc&&<>
      {calc.items.map((item,i)=>{const row=draft.goods.find(g=>g.id===item.id);const payments=(Array.isArray(item.payments)?item.payments:[]) as Payment[];const duty=payments.find(p=>p.code==='2010');const vat=payments.find(p=>p.code==='5060');
        const costs=cents(item.additionValue)-cents(item.deductionValue)+cents(item.indirectValue);
        const kinds=[...new Set(draft.costs.filter(c=>calc.costs.find(r=>r.id===c.id)?.allocations[String(item.id)]!==undefined).map(c=>(enumLabels[String(c.kind)]??String(c.kind)).toLowerCase()))];
        const price=row?.invoiceValue;
        const title=[`Товар ${i+1}`,row?.description?String(row.description):null,row?.commodityCode?tnved(String(row.commodityCode)):null].filter(Boolean).join(' · ');
        return <InfoBlock title={title} id={`calculation-goods-${String(item.id)}`} key={String(item.id)}>
          <KV label="Цена по инвойсу">{price!==undefined&&price!==null&&price!==''&&currency&&currency!=='KZT'&&invoiceRate?`${money(price)} ${currency} × ${invoiceRate} = ${money(item.nationalInvoiceValue)} KZT`:`${money(item.nationalInvoiceValue)} KZT`}</KV>
          {costs!==0&&<KV label={kinds.length?`Расходы (${kinds.join(', ')})`:'Расходы'}>{costs>0?'+':'−'} {money(Math.abs(costs)/100)} KZT</KV>}
          <KV label="Таможенная стоимость (графа 45)"><b>{money(item.customsValue)} KZT</b> · {money(item.customsValueUsd)} USD</KV>
          <KV label="Пошлина 2010">{cents(item.duty)===0?'0,00 KZT':duty?.rate&&/^[\d.]+$/.test(duty.rate)?<>{rate(duty.rate)} % от {money(duty.base)} = <b>{money(item.duty)} KZT</b></>:<>{dutyFormula(String(item.dutyFormulaText??''))} = <b>{money(item.duty)} KZT</b></>}</KV>
          <KV label="Сбор 1010"><b>{money(item.fee)} KZT</b>{calc.goodsCount>1?' (доля)':''}</KV>
          <KV label="НДС 5060">{vat?.rate?<>{rate(vat.rate)} % от {money(item.vatBase)} = <b>{money(item.vat)} KZT</b></>:<b>{money(item.vat)} KZT</b>}</KV>
          <KV label="Статистическая стоимость (графа 46)">{money(item.statisticalValue)} USD</KV>
          <PaymentsTable payments={payments} feeMultiplier={rules?.feeMultiplier!==undefined&&rules?.feeMultiplier!==null?String(rules.feeMultiplier):null}/>
        </InfoBlock>;})}
      {calc.costs.length>0&&<InfoBlock title="Распределение расходов">{calc.costs.map(c=>{const row=draft.costs.find(r=>r.id===c.id);const basis=BASIS[String(row?.allocationBasis??'')];
        return <KV key={c.id} label={`${enumLabels[c.kind]??c.kind}, ${money(c.converted)} KZT`}>{[basis,Object.entries(c.allocations).map(([id,value])=>`товар ${goodsNo(id)} — ${money(value)}`).join(' · ')].filter(Boolean).join(': ')}</KV>;})}</InfoBlock>}
      <InfoBlock title="Итоги">
        <KV label="Общая таможенная стоимость (графа 12)"><b>{money(calc.totals.customsValue)} KZT</b></KV>
        <KV label="Пошлина 2010">{money(calc.totals.duty)} KZT</KV>
        <KV label="Сбор 1010">{money(calc.totals.fee)} KZT</KV>
        <KV label="НДС 5060">{money(calc.totals.vat)} KZT</KV>
      </InfoBlock>
      <InfoBlock title="Уплата · графа B" id="section-graph-b">
        {!factsDeclared?<p className="note">Уплата не заявлена. Графа B печатной формы останется пустой; сведения об уплате вводятся на вкладке «Стоимость и платежи».</p>
        :<><table className="pt2 reconciliation-table"><thead><tr><th>Код</th><th>Платёж</th><th className="n">Начислено</th><th className="n">Уплачено</th><th><span className="visually-hidden">Сверка</span></th></tr></thead><tbody>
          {PAYMENT_CODES.filter(p=>cents(calc.totals[p.total])>0||cents(calc.actualPaid?.[p.code])>0).map(p=>{const accrued=cents(calc.totals[p.total]);const paid=cents(calc.actualPaid?.[p.code]);const shortfall=accrued-paid;
            return <tr key={p.code} className={shortfall>0?'warnrow underpaid':''} data-code={p.code}><td>{p.code}</td><td>{p.label}</td><td className="n">{money(accrued/100)}</td><td className="n">{money(paid/100)}</td><td className={shortfall>0?'w':''}>{shortfall>0?`недоплата ${money(shortfall/100)}`:shortfall<0?`переплата ${money(-shortfall/100)}`:<span aria-label="уплачено полностью">✓</span>}</td></tr>;})}
        </tbody></table><p className="note">Недоплата не запрещает печать.</p></>}
      </InfoBlock>
    </>}
  </div>;
}
