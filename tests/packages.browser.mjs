import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,count){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async n=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({goodsCount:n})});if(!response.ok)throw Error(await response.text());},count);await page.reload();await page.locator('#graph-2').waitFor();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('graph 6 is one number with 0 allowed; there are no package groups and the places of goods stay in graph 31',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await seed(page,2);
    await openTab(page,'transport');
    const count=page.getByRole('textbox',{name:/Всего грузовых мест/});
    await expect(count).toBeVisible();
    await expect(page.getByRole('button',{name:'Добавить грузовые места'})).toHaveCount(0);
    await expect(page.locator('.package-editor')).toHaveCount(0);
    await count.fill('0');await count.blur();
    await expect.poll(async()=>(await draft(page)).declaration.packageCount).toBe(0);
    await expect(page.locator('#graph-6')).not.toContainText('Укажите');
    // No free-standing groups of places: package rows of graph 31 always belong to a goods item.
    const current=await draft(page);assert.deepEqual((current.packages??[]).filter(row=>!row.goodsId),[]);
    await openTab(page,'goods');
    // Places and packages of a goods item are block 2 of graph 31 («34 PX-34»); partly filled places are not printed.
    await expect(page.locator('input[aria-label="Упаковка (графа 31): значение"]').first()).toHaveValue(/^34 PX-34/);
    await expect(page.getByRole('checkbox',{name:/Группа мест|Паллеты/})).toHaveCount(0);
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
