import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {chromium,expect} from '@playwright/test';
import {openTab,pickSource,toCalculation} from './support/tabs.mjs';

async function open(args){
 const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-calculation-session.php',...args],{encoding:'utf8'}));
 const browser=await chromium.launch({channel:'msedge',headless:true});
 const context=await browser.newContext({viewport:{width:1440,height:960}});
 await context.addCookies([{name:'customs_session',value:fixture.token,url:'http://127.0.0.1:8080',httpOnly:true,sameSite:'Strict'}]);
 return {browser,page:await context.newPage()};
}

test('calculation page shows a calculated result as read-only text blocks with one rate line per currency',async()=>{
 const {browser,page}=await open([]);
 try{
  await page.goto('http://127.0.0.1:8080');await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
  await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
  await expect(page.locator('#section-party')).toHaveCount(0);await expect(page.getByText('Продавец и покупатель для ДТС')).toHaveCount(0);
  const rates=page.locator('#section-rate');await expect(rates.getByRole('heading',{name:'Курсы валют'})).toBeVisible();await expect(rates).toContainText('USD — 455,63 KZT на 28.10.2026');
  await expect(page.locator('.calculation-page input, .calculation-page select, .calculation-page textarea')).toHaveCount(0);
  await expect(page.getByRole('button',{name:/Рассчитать|Пересчитать|Принять/})).toHaveCount(0);
  await expect(page.getByRole('button',{name:'Изменить данные',exact:true})).toBeEnabled();
  await expect(page.getByRole('button',{name:'Далее: декларация',exact:true})).toBeEnabled();
  await page.screenshot({path:'.local-tools/calculation-rates.png',fullPage:true});
 }finally{await browser.close();}
});

test('without a bank quote calculation explains the failure and the rate is entered in graph 23',async()=>{
 const {browser,page}=await open(['--without-rates']);
 try{
  await page.route('**/api/rates',route=>route.fulfill({status:503,json:{error:{code:'NBK_UNAVAILABLE',message:'НБРК временно недоступен.'}}}));
  await page.goto('http://127.0.0.1:8080');await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
  await expect(page.locator('#section-rate')).toContainText('USD — нет курса на дату декларации');
  await expect(page.locator('.calculation-page [role="alert"]')).toBeVisible();await expect(page.locator('.calculation-page input')).toHaveCount(0);
  await page.getByRole('button',{name:'Изменить данные',exact:true}).first().click();await openTab(page,'costs');
  const usd=page.locator('#graph-23').getByLabel('Курс USD к KZT');await usd.fill('459');await usd.press('Tab');
  await expect.poll(async()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.rates.find(r=>r.currency==='USD')?.source)).toBe('manual');
  await toCalculation(page);await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
  await expect(page.locator('#section-rate')).toContainText('USD — 459,00 KZT на 28.10.2026, вручную');
  await expect(page.getByRole('button',{name:'Далее: декларация',exact:true})).toBeEnabled();
  const rate=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.rates.find(r=>r.currency==='USD'));
  assert.equal(rate.nominal,'1');assert.equal(rate.source,'manual');
 }finally{await browser.close();}
});
