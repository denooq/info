import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {chromium,expect} from '@playwright/test';
import {openTab,pickSource,toCalculation} from './support/tabs.mjs';

test('DTS questionnaire defaults to "Нет", 7a unlocks 7b/7c, and the declaration step shows the printed PDF',async()=>{
 const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php'],{encoding:'utf8'}));
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try{
  const context=await browser.newContext({viewport:{width:1440,height:960}});
  await context.addCookies([{name:'customs_session',value:fixture.token,url:'http://127.0.0.1:8080',httpOnly:true,sameSite:'Strict'}]);
  const page=await context.newPage();await page.goto('http://127.0.0.1:8080');await page.locator('#graph-2').waitFor();await openTab(page,'costs');
  const dts=page.locator('#section-dts');await dts.scrollIntoViewIfNeeded();
  const related=dts.locator('[data-address="declaration/_/dtsRelatedParties"] select');
  const influence=dts.locator('[data-address="declaration/_/dtsRelationInfluence"] select');
  await expect(related).toHaveValue('no');await expect(influence).toBeDisabled();
  await related.selectOption('yes');await expect(influence).toBeEnabled({timeout:20000});
  await related.selectOption('no');await expect(influence).toBeDisabled({timeout:20000});
  await openTab(page,'goods');await pickSource(page.locator('[data-address="goods/goods-1/grossMass"]'),'27860 кг');
  await toCalculation(page);
  const next=page.getByRole('button',{name:'Далее: декларация',exact:true});
  await expect(next).toBeEnabled();await next.click();
  await expect(page.getByRole('tab',{selected:true})).toHaveText('Расчёт и печать');
  const frame=page.locator('iframe.declaration-preview');await expect(frame).toBeVisible();
  const src=await frame.getAttribute('src');assert.match(src,/^\/api\/print\/declaration\?v=\d+-/);
  const response=await page.request.get('http://127.0.0.1:8080'+src);
  assert.equal(response.status(),200);assert.equal(response.headers()['content-type'],'application/pdf');assert.match(response.headers()['content-security-policy'],/frame-ancestors 'self'/);
  assert.equal((await response.body()).subarray(0,4).toString(),'%PDF');
  await expect(page.getByRole('link',{name:'Скачать PDF'})).toHaveAttribute('download','declaration-project.pdf');
  await page.screenshot({path:'.local-tools/declaration-desktop.png'});
 }finally{await browser.close();}
});
