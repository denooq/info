import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({goodsCount:2,grossDistribution:true})});if(!response.ok)throw Error(await response.text());});await page.reload();await page.locator('#graph-2').waitFor();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('graph 35: the waybill gross is split by net mass only after «Распределить»',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await seed(page);
    await openTab(page,'goods');
    const notice=page.locator('.gross-distribution');
    await expect(notice).toContainText('333.333 / 666.667');
    assert.deepEqual((await draft(page)).goods.map(g=>g.grossMass),[null,null]);
    await notice.getByRole('button',{name:'Распределить'}).click();
    await expect.poll(async()=>(await draft(page)).goods.map(g=>g.grossMass)).toEqual(['333.333','666.667']);
    await expect(notice).toHaveCount(0);
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
