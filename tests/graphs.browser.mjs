import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {calculateButton,massCard,openTab,pickSource,saveMass} from './support/tabs.mjs';

test('the source panel offers only alternatives and an authentication failure retains edited inputs',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{viewport:{width:1440,height:960}});await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();
    async function fixture(count){await page.evaluate(async n=>{let s=await(await fetch('/api/session')).json();if(s.phase==='uploading')s=await(await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:'{}'})).json();await fetch('/fixture/candidates',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({count:n})});},count);await page.reload();await page.locator('#graph-2').waitFor();await openTab(page,'goods');}
    const mass=page.locator('[data-address="goods/goods-1/grossMass"]');const panel=page.getByRole('dialog',{name:'Источники значения'});
    let card;await fixture(1);card=await massCard(page);await expect(mass.locator('textarea')).toHaveValue('27860');await mass.getByRole('button',{name:'Источники значения'}).click();await expect(panel).toContainText('В поле');await expect(panel.getByRole('button',{name:'Изменить'})).toHaveCount(0);await panel.getByRole('button',{name:'Закрыть'}).click();await expect(panel).toHaveCount(0);
    await fixture(2);card=await massCard(page);await mass.getByRole('button',{name:'Источники значения'}).click();await expect(panel.getByRole('button',{name:'Изменить'})).toHaveCount(2);await expect(panel).toContainText('Транспортная накладная');await page.mouse.click(5,5);await expect(panel).toHaveCount(0);
    await pickSource(mass,'27860 кг');await expect(mass.locator('textarea')).toHaveValue('27860');await saveMass(card);
    const openDescription=page.locator('#goods-block-goods-1').getByRole('button',{name:'Изменить блок «Описание»'});if(await openDescription.count())await openDescription.click();
    const description=page.locator('[data-address="goods/goods-1/description"] textarea');await page.route('**/api/draft',route=>route.fulfill({status:401,json:{error:{code:'SESSION_REQUIRED',message:'Проверка cookie'}}}),{times:1});
    await description.fill('Несохранённый ввод при ошибке сессии');await description.blur();await expect(page.locator('.session-connection')).toBeVisible();await expect(description).toHaveValue('Несохранённый ввод при ошибке сессии');await expect(page.locator('#graph-35 input[aria-label="Графа 35: значение"]')).toHaveValue(/^27860,000 \//);
  }finally{await browser.close();await server.stop();}
});

test('graphs are split over tabs, graph 8 warning, five goods and a third calculation page',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{viewport:{width:1440,height:960}});const runtimeErrors=[];page.on('pageerror',e=>runtimeErrors.push(e.message));await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();
    const seeded=await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();return(await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({goodsCount:5})})).json();});assert.equal(seeded.reviewValidation.valid,true,JSON.stringify(seeded.reviewValidation));
    await page.reload();await page.getByRole('heading',{name:'Проверьте данные декларации',exact:true}).waitFor();
    const shown=async()=>page.locator('.review-page [data-graph-id]').evaluateAll(rows=>rows.map(row=>row.dataset.graphId));
    assert.deepEqual(await shown(),['2','8','9','14']);
    await openTab(page,'transport');assert.deepEqual(await shown(),['15','16','17','18','21','19','29','30','6']);
    await openTab(page,'goods');await expect(page.locator('article.goods-block')).toHaveCount(5);assert.equal((await shown()).filter(id=>id==='35').length,5);
    const card2=await massCard(page,2);await card2.locator('[data-address="goods/goods-2/grossMass"] textarea').fill('28100');await saveMass(card2);
    await expect(card2.locator('input[aria-label="Графа 35: значение"]')).toHaveValue(/^28100,000 \//);
    await expect(page.locator('#graph-35 input[aria-label="Графа 35: значение"]')).toHaveValue(/^27860,000 \//);
    await openTab(page,'costs');assert.deepEqual((await shown()).slice(0,5),['54','22','20','24','11']);await expect(page.locator('#graph-22 #graph-23')).toBeVisible();
    await openTab(page,'parties');const consignee=page.locator('[data-address="graph/8/_"] textarea');await consignee.fill('');await consignee.blur();await expect(page.locator('.review-footer strong')).toHaveText('предупреждений: 1');
    const review=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).reviewValidation);assert.deepEqual(review.errors.map(e=>[e.address,e.severity]),[['graph/8/_','warning']]);
    await consignee.fill('Проверочный получатель');await consignee.blur();const calculate=await calculateButton(page);await expect(calculate).toBeEnabled();await calculate.click();await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
    await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();await page.getByRole('link',{name:'Скачать PDF'}).waitFor();await openTab(page,'parties');
    await page.setViewportSize({width:390,height:844});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    assert.deepEqual(runtimeErrors,[]);
  }finally{await browser.close();await server.stop();}
});
