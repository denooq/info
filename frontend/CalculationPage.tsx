import {useEffect,useRef} from 'react';
import {TariffInfo} from './TariffInfo';
import {RateLine} from './RateLine';
import {SourcePopover} from './SourcePopover';
import type {Session} from './types';

export type Calculation={dataRevision:number;ruleHash?:string;hash:string;goodsCount:number;sheetCount:number;packageCount:number;items:Record<string,unknown>[];totals:Record<string,string>;costs:{id:string;kind:string;converted:string;effective:string;allocations:Record<string,string>}[];actualPaid:Record<string,string>;graphB:Record<string,string>;consistent:boolean;proposals:Record<string,{value:string;calculated:string;matches:boolean}>};
const labels:Record<string,string>={nationalInvoiceValue:'Цена по инвойсу, KZT',indirectValue:'Косвенные платежи, KZT',basisValue:'Основа стоимости, KZT',additionValue:'Начисления, KZT',deductionValue:'Вычеты, KZT',customsValue:'Таможенная стоимость, KZT',customsValueUsd:'Таможенная стоимость, USD',statisticalValue:'Статистическая стоимость, USD',fee:'Таможенный сбор 1010, KZT',duty:'Пошлина 2010, KZT',vatBase:'База НДС, KZT',vat:'НДС 5060, KZT',accruedTotal:'Всего начислено, KZT',invoiceTotal:'По инвойсу'};
type Props={session:Session;busy:boolean;errors:string[];onRecalculate:()=>void;onBack:()=>void;onNext:()=>void};

/** Calculation result: read-only text blocks. Inputs live on the review page; a stale result is recalculated once on opening. */
export function CalculationPage({session,busy,errors,onRecalculate,onBack,onNext}:Props) {
  const calc=session.calculation as Calculation|null;const rules=session.draft.statutoryRules;
  const current=!!calc&&calc.dataRevision===session.dataRevision&&calc.ruleHash===rules?.hash;
  const attempted=useRef<number|null>(null);
  useEffect(()=>{if(!current&&!busy&&attempted.current!==session.dataRevision){attempted.current=session.dataRevision;onRecalculate();}},[current,busy,session.dataRevision]);
  const goodsNo=(id:string)=>session.draft.goods.findIndex(g=>g.id===id)+1;
  return <div className="calculation-page"><div className="page-intro"><h1>Расчёт декларации</h1><p>Результат по данным проверки. Чтобы изменить суммы, измените данные на странице проверки.</p></div>
    {errors.length>0&&<div className="notice error" role="alert"><p>{errors.join(' ')}</p><button className="secondary" disabled={busy} onClick={onBack}>Изменить данные</button></div>}
    {!current&&errors.length===0&&<p className="loading" role="status">Выполняем расчёт…</p>}
    {rules&&<section className="form-section info-block statutory-summary" id="section-statutory"><h2>Нормативные ставки</h2><dl><dt>Расчётная дата</dt><dd>{rules.date}</dd><dt>МРП</dt><dd>{rules.fee===null?'Нет правила на эту дату':`${rules.mrp} KZT`}</dd><dt>Таможенный сбор на декларацию</dt><dd>{rules.fee===null?'Не определён':`${rules.feeMultiplier} МРП = ${rules.fee} KZT`}</dd><dt>База НДС</dt><dd>Таможенная стоимость + пошлина + доля сбора</dd></dl><p className="muted">{rules.coverage}</p><SourcePopover label="Источники и период действия">{Object.entries(rules.sources).map(([kind,url])=><span key={kind}><a href={url} target="_blank" rel="noreferrer">{{mrp:'МРП',fee:'Таможенный сбор',vat:'Ставка НДС',vatBasis:'База НДС'}[kind]??kind}</a></span>)}<span>{rules.effectiveFrom} — {rules.effectiveTo}; проверено {rules.verifiedOn}; {rules.version}</span></SourcePopover></section>}
    <RateLine session={session}/>
    {current&&calc&&<>
      <section className="form-section info-block calculation-summary"><span>Товаров <strong>{calc.goodsCount}</strong></span><span>Листов ДТ <strong>{calc.sheetCount}</strong></span><span>Грузовых мест <strong>{calc.packageCount}</strong></span></section>
      {calc.items.map((item,i)=>{const row=session.draft.goods.find(g=>g.id===item.id);return <section className="form-section info-block" id={`calculation-goods-${String(item.id)}`} key={String(item.id)}><h2>Расчёт · товар {i+1}</h2>
        {row&&<TariffInfo row={row}/>}
        <p className="statutory-vat">НДС: {rules?.goods[String(item.id)]?.vatRate?`${rules.goods[String(item.id)].vatRate}%`:'не определён'}</p>
        <p className="formula-note">Стоимость = цена по курсу + косвенные платежи + начисления − вычеты. Пошлина: {String(item.dutyFormulaText??'')}. НДС = (стоимость + пошлина + сбор) × ставка / 100.</p>
        {Array.isArray(item.dutyTrace)&&<details className="tariff-trace"><summary>Компоненты пошлины в KZT</summary>{(item.dutyTrace as Record<string,string>[]).map((part,index)=><p key={index}>{part.kind}: {part.amount} KZT</p>)}</details>}
        <dl className="result-list">{Object.entries(labels).filter(([key])=>key in item).map(([key,label])=><div className="result-row" key={key}><dt>{label}</dt><dd>{String(item[key])}</dd></div>)}</dl>
      </section>;})}
      {calc.costs.length>0&&<section className="form-section info-block"><h2>Распределение расходов</h2>{calc.costs.map(c=><div className="cost-result" key={c.id}><strong>{c.kind}: {c.converted} KZT</strong><p>Включено: {c.effective} KZT</p>{Object.entries(c.allocations).map(([id,value])=><p key={id}>Товар {goodsNo(id)}: {value} KZT</p>)}</div>)}</section>}
      <section className="form-section info-block"><h2>Итоги</h2><dl className="result-list">{Object.entries(calc.totals).map(([key,value])=><div className="total-row" key={key}><dt>{labels[key]??key}</dt><dd><strong>{value}</strong></dd></div>)}</dl><p className="muted">Начисление не подтверждает уплату. Графа «В» заполняется по платёжным документам.</p>{Object.entries(calc.graphB).map(([code,value])=><p key={code}>Уплачено {code}: {value} KZT</p>)}</section>
    </>}
    <div className="review-footer"><button className="secondary" disabled={busy} onClick={onBack}>Изменить данные</button><button className="primary" disabled={busy||!current||!calc?.consistent} onClick={onNext}>Далее: декларация</button></div>
  </div>;
}
