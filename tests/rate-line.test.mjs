import {test} from 'node:test';
import assert from 'node:assert/strict';
import {formatRate,neededCurrencies,rateLine,rateText} from '../frontend/rates.ts';

const base={declaration:{invoiceCurrency:'CNY',signatureDate:'2026-12-09'},costs:[],goods:[{id:'goods-1',dutyFormula:'advalorem'}],rates:[]};
const quote=(id,currency,value,nominal='1',extra={})=>({id,currency,value,nominal,date:'2026-12-09',source:'https://nationalbank.kz',confirmed:true,...extra});

test('rates block lists each needed currency per one unit with its date and source',()=>{
  const draft={...base,rates:[quote('rate-usd','USD','459'),quote('rate-cny','CNY','68.81')]};
  assert.deepEqual(rateLine(draft,{}).items.map(rateText),['CNY — 68,81 KZT на 09.12.2026, НБРК','USD — 459,00 KZT на 09.12.2026, НБРК']);
  assert.equal(formatRate('0.3432'),'0,3432');
  assert.equal(rateText(rateLine({...base,rates:[quote('rate-krw','KRW','34.32','100')],declaration:{invoiceCurrency:'KRW',signatureDate:'2026-12-09'}},{}).items[0]),'KRW — 0,3432 KZT на 09.12.2026, НБРК');
});

test('a quote of another day does not count and a cost currency is needed too',()=>{
  const draft={...base,costs:[{id:'cost-1',currency:'EUR'}],rates:[quote('rate-usd','USD','459'),quote('rate-cny','CNY','68.81',{},{date:'2026-12-08'})]};
  assert.deepEqual(neededCurrencies(draft),['CNY','EUR','USD']);
  assert.deepEqual(rateLine(draft,{}).items.map(item=>[item.currency,item.value]),[['CNY',''],['EUR',''],['USD','459,00']]);
});

test('a manual quote is marked and KZT invoices only need USD',()=>{
  const draft={...base,declaration:{invoiceCurrency:'KZT',signatureDate:'2026-12-09'},rates:[quote('rate-usd','USD','460',undefined,{source:'manual'})]};
  assert.deepEqual(rateLine(draft,{}).items.map(rateText),['USD — 460,00 KZT на 09.12.2026, вручную']);
});
