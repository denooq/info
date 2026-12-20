import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('graph 1 is hidden; graph 7 is one list «Нет» or a code on «Опросник» with a Modal on «Нет»',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    // Graph 1 is not shown: the MVP declares IM 40 ЭД only.
    await expect(page.locator('#header-procedure')).toHaveCount(0);
    // Graph 7 (DT-07) is one list on «Опросник»: «Нет» by default or a feature code.
    await page.getByRole('tab',{name:'Опросник'}).click();
    const feature=page.locator('[data-graph="7"] input[role="combobox"]');
    await expect(feature).toHaveValue('Нет');
    await feature.click();await page.getByRole('option',{name:/^ПТД · /}).click();
    await expect.poll(async()=>(await draft(page)).declaration.referenceNumber).toBe('ПТД');
    await expect.poll(async()=>(await draft(page)).declaration.referenceApplicable).toBe(true);
    // «Нет» on a filled code asks first; «Отмена» keeps the code, «Исключить» clears it.
    const none=async()=>{await feature.click();await page.locator('.search-select-options').getByRole('option',{name:'Нет',exact:true}).click();};
    await none();
    const ask=page.getByRole('dialog',{name:'Исключить данные?'});await expect(ask).toContainText('Графа 7 · особенность ПТД');
    await ask.getByRole('button',{name:'Отмена'}).click();await expect(feature).toHaveValue(/^ПТД · /);
    assert.equal((await draft(page)).declaration.referenceNumber,'ПТД');
    await none();await ask.getByRole('button',{name:'Исключить'}).click();
    await expect.poll(async()=>(await draft(page)).declaration.referenceNumber).toBe(null);await expect(feature).toHaveValue('Нет');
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
    assert.equal(await dialog.getByRole('spinbutton').count(),0);
    const checks=dialog.getByRole('checkbox');assert.ok(await checks.count()>=2);await checks.nth(0).check();await checks.nth(1).check();
    const inputs=dialog.getByRole('spinbutton');assert.equal(await inputs.count(),2);assert.match(await inputs.nth(0).inputValue(),/^[1-9]\d*$/);
    await inputs.nth(0).fill('3');await inputs.nth(1).fill('4');await dialog.getByRole('button',{name:'Сохранить'}).click();
    await expect(graph4.getByLabel('Значение графы 4')).toHaveText('2/7');
    const d=(await draft(page)).declaration;assert.deepEqual([d.specificationsApplicable,d.specificationDocuments,d.specificationSheets],[true,2,7]);
  }finally{await browser.close();await server.stop();}
});
