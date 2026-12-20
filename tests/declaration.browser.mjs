import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {authCookie,newContext,newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {answer,massCard,openTab,pickSource,saveMass,toCalculation} from './support/tabs.mjs';

test('DTS questionnaire on «Вопросы» defaults to "Нет", 7a unlocks 7b/7c; the calculation tab reconciles payments and serves the printed PDF',async()=>{
 const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php'],{encoding:'utf8'}));
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try{
  const context=await newContext(browser,{viewport:{width:1440,height:960}});
  await context.addCookies([{name:'customs_session',value:fixture.token,url:'http://127.0.0.1:8080',httpOnly:true,sameSite:'Strict'},authCookie(fixture.authToken)]);
  const page=await context.newPage();await page.goto('http://127.0.0.1:8080/#dt40');await page.locator('#graph-2').waitFor();await openTab(page,'questions');
  const related=page.locator('[data-question="dtsRelatedParties"]');const influence=page.locator('[data-question="dtsRelationInfluence"]');
  await expect(related.locator('select')).toHaveValue('no');await expect(influence.locator('select')).toBeDisabled();
  await answer(page,'dtsRelatedParties','Да');await expect(influence.locator('select')).toBeEnabled({timeout:20000});
  await answer(page,'dtsRelatedParties','Нет');await expect(influence.locator('select')).toBeDisabled({timeout:20000});
  // Payment facts: one payment document of 1000 KZT against the fee leaves an underpayment.
  await answer(page,'paid','Да');await openTab(page,'costs');
  await page.getByRole('button',{name:'+ Добавить платёж',exact:true}).click();
  const payment=page.getByRole('table',{name:'Платёжные документы'}).locator('.entity-table-row:not(.entity-table-head)').first();await payment.waitFor();
  const code=payment.locator('[data-address$="/code"] input[role="combobox"]');await code.fill('1010');await page.getByRole('option',{name:/^1010/}).first().click();
  const fill=async(key,value)=>{const field=payment.locator(`[data-address$="/${key}"] textarea`);await field.fill(value);await field.blur();
    // Each blur save lands before the next field is typed, as a person would wait for it.
    await expect.poll(()=>page.evaluate(async(k)=>(await(await fetch('/api/session')).json()).draft.payments?.[0]?.[k],key)).toBe(value);};
  await fill('amount','1000');await fill('source','Платёжное поручение');await fill('documentNumber','ПП-1187');
  const date=payment.locator('[data-address$="/date"] input[type="date"]');await date.fill('2026-12-10');await date.blur();
  await expect.poll(()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.payments?.[0]?.documentNumber)).toBe('ПП-1187');
  await openTab(page,'goods');const card=await massCard(page);await pickSource(card.locator('[data-address="goods/goods-1/grossMass"]'),'27860 кг');await saveMass(card);
  await toCalculation(page);
  // "Расчёт и печать": amount payable with the PDF link on top, read-only blocks, reconciliation and the printed form.
  const banner=page.getByRole('region',{name:'Всего начислено к уплате'});await expect(banner).toContainText('KZT');
  await expect(page.getByRole('tab',{selected:true})).toHaveText('Расчёт и печать');
  const download=banner.getByRole('link',{name:'Скачать PDF'});await expect(download).toHaveAttribute('target','_blank');await expect(download).not.toHaveAttribute('download',/.*/);
  await expect(page.locator('.calculation-page input, .calculation-page select, .calculation-page textarea')).toHaveCount(0);
  await expect(page.getByRole('button',{name:/Изменить данные|Далее: декларация/})).toHaveCount(0);
  const fee=page.locator('#section-graph-b tr[data-code="1010"]');await expect(fee).toHaveClass(/underpaid/);await expect(fee).toContainText('недоплата');await expect(fee).toContainText('1 000,00');
  await expect(page.locator('#section-graph-b')).toContainText('Недоплата не запрещает печать.');
  await expect(page.locator('#section-print')).toHaveCount(0);await expect(page.getByRole('link',{name:'Предпросмотр'})).toHaveCount(0);
  const src=await download.getAttribute('href');assert.match(src,/^\/api\/print\/declaration\?v=\d+-/);
  const response=await page.request.get('http://127.0.0.1:8080'+src);
  assert.equal(response.status(),200);assert.equal(response.headers()['content-type'],'application/pdf');
  assert.equal((await response.body()).subarray(0,4).toString(),'%PDF');
  await page.screenshot({path:'.local-tools/declaration-desktop.png',fullPage:true});
 }finally{await browser.close();}
});
