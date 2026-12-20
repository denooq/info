import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('graph 1 is hidden; graph 7 is a question on «Вопросы» with a Modal on «Нет»',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    // Graph 1 is not shown: the MVP declares IM 40 ЭД only.
    await expect(page.locator('#header-procedure')).toHaveCount(0);
    // Graph 7 (DT-07) is a question on «Вопросы»: «Нет» by default, the code appears with «Да».
    await page.getByRole('tab',{name:'Вопросы'}).click();
    const block=page.locator('[data-graph="7"]');const applicable=block.locator('#header-feature-applicable');
    await expect(applicable).toHaveValue('no');await expect(block.locator('.feature-code')).toHaveCount(0);
    await applicable.selectOption('yes');
    const feature=block.locator('.feature-code input');await expect(feature).toBeEnabled();
    await expect(page.locator('#notifications')).toContainText('Выберите особенность декларирования');
    await feature.click();await page.getByRole('option',{name:/^ПТД · /}).click();
    await expect.poll(async()=>(await draft(page)).declaration.referenceNumber).toBe('ПТД');
    // «Нет» on a filled code asks first; «Отмена» keeps the code, «Исключить» clears it.
    await applicable.selectOption('no');
    const ask=page.getByRole('dialog',{name:'Исключить данные?'});await expect(ask).toContainText('Графа 7 · особенность ПТД');
    await ask.getByRole('button',{name:'Отмена'}).click();await expect(applicable).toHaveValue('yes');
    assert.equal((await draft(page)).declaration.referenceNumber,'ПТД');
    await applicable.selectOption('no');await ask.getByRole('button',{name:'Исключить'}).click();
    await expect.poll(async()=>(await draft(page)).declaration.referenceNumber).toBe(null);await expect(applicable).toHaveValue('no');
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});

test('graph 4 under the documents table: «lists/sheets» from the documents marked as lists, grey when there are none',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page,{goodsCount:1});
    await page.getByRole('tab',{name:'Документы'}).click();await page.locator('#graph-4').waitFor();
    const graph4=page.locator('#graph-4');
    await expect(graph4.getByLabel('Значение графы 4')).toHaveText('не заполняется — перечней нет');
    await graph4.getByRole('button',{name:'Перечни…'}).click();
    const dialog=page.getByRole('dialog',{name:'Перечни к декларации · графа 4'});
    const inputs=dialog.getByRole('spinbutton');assert.ok(await inputs.count()>=2);
    await inputs.nth(0).fill('3');await inputs.nth(1).fill('4');await dialog.getByRole('button',{name:'Сохранить'}).click();
    await expect(graph4.getByLabel('Значение графы 4')).toHaveText('2/7');
    const d=(await draft(page)).declaration;assert.deepEqual([d.specificationsApplicable,d.specificationDocuments,d.specificationSheets],[true,2,7]);
  }finally{await browser.close();await server.stop();}
});
