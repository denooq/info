import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('«Товары»: graph 37 shows the current procedure, graph 39 opens the quota fields, graph 40 waits for a previous procedure (6.7–6.9)',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    await openTab(page,'goods');
    // Graph 37: «4000 000»; the card names the current procedure from graph 1.
    const g37=page.locator('#graph-37');
    await expect(g37.locator('input[aria-label="Графа 37: значение"]')).toHaveValue('4000 000');
    await g37.getByRole('button',{name:'Изменить графу 37'}).click();
    await expect(g37.locator('.graph-editor-panel')).toContainText('Текущая процедура: 40 (из графы 1)');
    await g37.getByRole('button',{name:'Отмена',exact:true}).click();
    // Graph 39: grey fields until «Да»; the summary is the printed text.
    const g39=page.locator('#graph-39');
    const grey=g39.locator('fieldset.conditional-field');
    await expect(grey).toHaveAttribute('title','Доступно, если на вопрос о квоте ответ «Да»');
    await g39.locator('[data-question="quota:goods-1"] select').selectOption('yes');
    await expect(grey).toHaveCount(0);
    const remainder=g39.getByRole('textbox',{name:/^Остаток до списания/});await remainder.fill('10000');await remainder.blur();
    await expect.poll(async()=>(await draft(page)).goods[0].quotaRemainder).toBe('10000');
    const writeOff=g39.getByRole('textbox',{name:/^Списывается сейчас/});await writeOff.fill('4000');await writeOff.blur();
    await expect.poll(async()=>(await draft(page)).goods[0].quotaWriteOff).toBe('4000');
    await expect(g39.locator('.graph-hint')).toHaveText(/^10000.*\/4000$/);
    // Graph 40: the group is grey with previous procedure 00.
    const g40=page.locator('#graph-40');
    await expect(g40.locator('fieldset.conditional-field')).toHaveAttribute('title','Доступно при предшествующей процедуре в графе 37');
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
