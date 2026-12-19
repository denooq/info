import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('page header: graph 1 is IM 40 ED with the other procedures grey; graph 7 is a conditional block with a Modal on switching off',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    const header=page.getByRole('region',{name:'Шапка декларации'});
    // Graph 1 (DT-01, UI-02): the procedure is chosen from the catalog; the MVP declares IM 40 only.
    const procedure=header.locator('#header-procedure');
    await expect(procedure).toHaveValue('40');await expect(procedure.locator('option:checked')).toHaveText('ИМ 40 ЭД');
    assert.ok(await procedure.locator('option[disabled]').count()>0);
    // Graph 7 (DT-07, UI-05): no feature by default; the details are grey with the condition in the tooltip.
    const block=header.locator('[data-conditional="header-feature-applicable"]');const details=block.locator('.conditional-details');
    await expect(block.getByRole('checkbox',{name:'Особенность декларирования'})).not.toBeChecked();
    await expect(details).toHaveAttribute('title','Отметьте «Особенность декларирования», если она применяется');
    await expect(block.getByRole('combobox')).toBeDisabled();
    await block.getByRole('checkbox',{name:'Особенность декларирования'}).check();
    const feature=block.getByRole('combobox');await expect(feature).toBeEnabled();
    await expect(page.locator('#notifications')).toContainText('Выберите особенность декларирования');
    await feature.click();await page.getByRole('option',{name:/^ПТД · /}).click();
    await expect.poll(async()=>(await draft(page)).declaration.referenceNumber).toBe('ПТД');
    // Switching off a filled block asks first; «Отмена» keeps the code, «Исключить» clears it.
    await block.getByRole('checkbox').click();
    const ask=page.getByRole('dialog',{name:'Исключить данные?'});await expect(ask).toContainText('Графа 7 · особенность ПТД');
    await ask.getByRole('button',{name:'Отмена'}).click();await expect(block.getByRole('checkbox')).toBeChecked();
    assert.equal((await draft(page)).declaration.referenceNumber,'ПТД');
    await block.getByRole('checkbox').click();await ask.getByRole('button',{name:'Исключить'}).click();
    await expect.poll(async()=>(await draft(page)).declaration.referenceNumber).toBe(null);await expect(block.getByRole('checkbox')).not.toBeChecked();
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
