import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('«Товары»: «Марки и маркировка» is inside the «Описание» pencil of graph 31 and opens each subfield after «Да»',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    await openTab(page,'goods');
    const description=page.locator('#goods-block-goods-1 .block-description');const block=description.locator('.block-marks');
    await expect(page.locator('#goods-block-goods-1 .graph-block-31.block-marks')).toHaveCount(0);
    const pencil=description.getByRole('button',{name:'Изменить блок «Описание»'});if(await pencil.count())await pencil.click();
    await expect(block.locator('.marks-title')).toHaveText('Марки и маркировка');
    // «Нет» by default.
    await expect(block.locator('[data-question="exciseStamps:goods-1"] select')).toHaveValue('no');
    // The fields of a question are hidden until «Да».
    const input=block.getByRole('textbox',{name:/^Акцизные марки/});await expect(input).toHaveCount(0);
    await block.locator('[data-question="exciseStamps:goods-1"] select').selectOption('yes');
    await input.fill('АА 0000001–0000100, 100');await input.blur();
    await expect.poll(async()=>(await draft(page)).goods[0].exciseStamps).toBe('АА 0000001–0000100, 100');
    await expect(block.locator('.graph-hint')).toHaveText('4. АА 0000001–0000100, 100');
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
