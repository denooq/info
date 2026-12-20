import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {authCookie,newContext,newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {openTab,pickSource,toCalculation} from './support/tabs.mjs';

async function open(args){
 const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-calculation-session.php',...args],{encoding:'utf8'}));
 const browser=await chromium.launch({channel:'msedge',headless:true});
 const context=await newContext(browser,{viewport:{width:1440,height:960}});
 await context.addCookies([{name:'customs_session',value:fixture.token,url:'http://127.0.0.1:8080',httpOnly:true,sameSite:'Strict'},authCookie(fixture.authToken)]);
 return {browser,page:await context.newPage()};
}

test('calculation page shows a calculated result as read-only text blocks with one rate line per currency',async()=>{
 const {browser,page}=await open([]);
 try{
  await page.goto('http://127.0.0.1:8080/#dt40');await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
  await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
  await expect(page.locator('#section-party')).toHaveCount(0);await expect(page.getByText('Продавец и покупатель для ДТС')).toHaveCount(0);
  const rates=page.locator('#section-rate');await expect(rates.getByRole('heading',{name:'Курсы валют'})).toBeVisible();await expect(rates.locator('.kv').filter({hasText:'USD'})).toContainText('455,63 KZT на 28.10.2026, вручную');
  // Mockup tab6: grey-headed blocks, four total lines, no counters or tariff block, sheets listed in print order.
  await expect(page.getByRole('region',{name:'Итоги'}).locator('.kv')).toHaveCount(4);await expect(page.getByRole('region',{name:'Итоги'})).not.toContainText('По инвойсу');
  await expect(page.getByRole('region',{name:'Нормативные ставки'})).toContainText('6 МРП = 25 950,00 KZT');await expect(page.getByText('Источники и период действия')).toHaveCount(0);
  const goods=page.getByRole('region',{name:/^Товар 1 · /});await expect(goods).toContainText('× 455,63 =');await expect(goods.locator('.kv').filter({hasText:'Пошлина 2010'})).toContainText(/% от [\d\s ]+,\d{2} = [\d\s ]+,\d{2} KZT/);await expect(goods).toContainText('(графа 46)');
  // UI-09 (8.2): graph 47 of the goods item as a table «Вид | Основа | Ставка | Сумма | СП», the fee at «6 МРП».
  const g47=goods.getByRole('table',{name:'Графа 47 · исчисление платежей'});await expect(g47.locator('thead th')).toHaveText(['Вид','Основа начисления','Ставка','Сумма, KZT','СП']);await expect(g47.locator('tr[data-code="1010"]')).toContainText('6 МРП');await expect(g47.locator('tr[data-code="5060"]')).toContainText('16 %');
  await expect(page.locator('.calculation-summary, .tariff-info')).toHaveCount(0);
  await expect(page.locator('#section-print')).toHaveCount(0);
  await expect(page.locator('.calculation-page input, .calculation-page select, .calculation-page textarea')).toHaveCount(0);
  await expect(page.getByRole('button',{name:/Рассчитать|Пересчитать|Принять/})).toHaveCount(0);
  await expect(page.getByRole('button',{name:/Изменить данные|Далее: декларация/})).toHaveCount(0);
  await expect(page.getByRole('region',{name:'Всего начислено к уплате'}).getByRole('link',{name:'Скачать PDF'})).toHaveAttribute('target','_blank');
  await page.screenshot({path:'.local-tools/calculation-rates.png',fullPage:true});
 }finally{await browser.close();}
});

test('without a bank quote calculation explains the failure and the rate is entered in graph 23',async()=>{
 const {browser,page}=await open(['--without-rates']);
 try{
  await page.route('**/api/rates',route=>route.fulfill({status:503,json:{error:{code:'NBK_UNAVAILABLE',message:'НБРК временно недоступен.'}}}));
  await page.goto('http://127.0.0.1:8080/#dt40');await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
  await expect(page.locator('#section-rate .kv').filter({hasText:'USD'})).toContainText('нет курса на дату декларации');
  await expect(page.locator('#notifications [role="alert"]')).toBeVisible();await expect(page.locator('.calculation-page input')).toHaveCount(0);
  await openTab(page,'costs');
  const usd=page.locator('#graph-23').getByLabel('Курс USD к KZT');await usd.fill('459');const reason=page.locator('#graph-23').getByLabel('Обоснование курса USD');await reason.fill('НБРК временно недоступен');await reason.blur();
  await expect.poll(async()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.rates.find(r=>r.currency==='USD')?.source)).toBe('manual');
  await toCalculation(page);await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
  await expect(page.locator('#section-rate .kv').filter({hasText:'USD'})).toContainText('459,00 KZT на 28.10.2026, вручную');
  await expect(page.getByRole('link',{name:'Скачать PDF'})).toBeVisible();
  const rate=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.rates.find(r=>r.currency==='USD'));
  assert.equal(rate.nominal,'1');assert.equal(rate.source,'manual');assert.equal(rate.manualReason,'НБРК временно недоступен');
 }finally{await browser.close();}
});
