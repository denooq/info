import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('«Товары»: block «Марки и маркировка» of graph 31 opens each subfield after «Да» (task 6.2)',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    await openTab(page,'goods');
    const block=page.locator('#goods-block-goods-1 .block-marks');
    await expect(block.locator('.block-title')).toHaveText('Марки и маркировка');
    const stamps=block.locator('fieldset.conditional-field',{hasText:'Акцизные марки'});
    await expect(stamps).toHaveAttribute('title','Доступно, если товар маркируется акцизными марками');
    await block.locator('[data-question="exciseStamps:goods-1"] select').selectOption('yes');
    await expect(stamps).toHaveCount(0);
    const input=block.getByRole('textbox',{name:/^Акцизные марки/});
    await input.fill('АА 0000001–0000100, 100');await input.blur();
    await expect.poll(async()=>(await draft(page)).goods[0].exciseStamps).toBe('АА 0000001–0000100, 100');
    await expect(block.locator('.graph-hint')).toHaveText('4. АА 0000001–0000100, 100');
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
