import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {answerQuestions,calculateButton,closeNotifications} from './support/tabs.mjs';

async function open(page){await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();}
/** Choosing files uploads them and starts recognition in the same action. */
async function attach(page){
  await expect(page.getByRole('button',{name:'Распознать документы',exact:true})).toHaveCount(0);
  const chooser=page.waitForEvent('filechooser');await page.getByRole('button',{name:'Выбрать документы',exact:true}).click();
  await(await chooser).setFiles(['reference/source-documents/example2/авиа.pdf','reference/source-documents/смр.pdf']);
  await expect(page.locator('.preloader')).toContainText('Определяем виды документов');await expect(page.locator('.preloader')).toContainText('Распознано файлов: 0 из 2');
}
const preloader=page=>page.locator('.preloader');
const documentsHeading=page=>page.locator('.documents-table [data-block]').first();
const reviewHeading=page=>page.getByRole('heading',{name:'Проверьте данные декларации',exact:true});
async function stage(page,stage){
  await page.evaluate(async stage=>{const s=await(await fetch('/api/session')).json();const r=await fetch('/fixture/recognition',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({stage})});if(!r.ok)throw new Error(await r.text());},stage);
}
async function poll(page){await page.clock.runFor(2600);}

test('manual batch shows file progress, survives refresh, waits for mapping and navigates even for an immediate cache hit',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser);let starts=0;page.on('request',r=>{if(r.url().endsWith('/api/recognize'))starts++;});
    await page.goto(server.base);await open(page);await page.clock.install();await attach(page);
    await expect(preloader(page)).toContainText('0 из 2');await expect.poll(()=>starts).toBe(1);
    await expect(page.getByRole('button',{name:'Выбрать документы',exact:true})).toBeDisabled();
    await stage(page,'partial');await poll(page);await expect(preloader(page)).toContainText('1 из 2');
    await page.reload();await expect(preloader(page)).toContainText('1 из 2');assert.equal(starts,1);
    await stage(page,'mapping');await poll(page);await expect(preloader(page)).toContainText('Документы распознаны. Определяем виды и заполняем графы с помощью ИИ');await expect(preloader(page)).not.toContainText('2 из 2');
    await expect(page.getByRole('heading',{name:'Проверьте данные декларации',exact:true})).toHaveCount(0);
    const expiry=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).expiresAt);
    await stage(page,'success');await poll(page);await expect(preloader(page)).toHaveCount(0);await expect(page.locator('.documents-table [data-block]')).toHaveCount(2);
    await expect(page.getByRole('tab',{name:'Участники'})).toBeDisabled();
    assert.equal(await page.evaluate(async()=>(await(await fetch('/api/session')).json()).expiresAt),expiry);
    // Recognition leads to «Опросник»; once they are answered the graph tabs open.
    await page.getByRole('button',{name:'Распознать',exact:true}).click();await expect(page.getByRole('tab',{name:'Опросник'})).toHaveAttribute('aria-selected','true');await answerQuestions(page);
    await reviewHeading(page).waitFor();await expect(page.locator('.review-page[data-tab="parties"] #graph-2')).toBeVisible();
    await expect(page.getByRole('tab',{name:'Участники'})).toHaveAttribute('aria-selected','true');
    await closeNotifications(page);await page.getByRole('tab',{name:'Документы'}).click();await expect(page.locator('.documents-table [data-block]')).toHaveCount(2);
    await page.getByRole('button',{name:'Распознать',exact:true}).click();await reviewHeading(page).waitFor();assert.equal(starts,1);
    const current=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));assert.ok(current.jobs.every(j=>!['queued','running'].includes(j.status)));
  } finally {await browser.close();await server.stop();}
});

for(const outcome of ['partial-error','all-error','mapping-error'])test(`terminal ${outcome} opens manual review with diagnostics and retains the calculation gate`,async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser);await page.goto(server.base);await open(page);await page.clock.install();await attach(page);
    if(outcome==='partial-error') {
      await stage(page,'mapping-partial');await poll(page);await expect(preloader(page)).toContainText('Документы распознаны');await expect(preloader(page)).toContainText('ошибок распознавания: 1');
    }
    await stage(page,outcome);await poll(page);await expect(preloader(page)).toHaveCount(0);await expect(page.getByText('Проверочная конечная ошибка обработки.',{exact:true})).toBeVisible();
    // Files that failed recognition are listed at the bottom and going on asks for a confirmation.
    if(outcome!=='mapping-error')await expect(page.locator('.unrecognized-files')).toContainText('Не все документы распознаны');
    await page.getByRole('button',{name:'Распознать',exact:true}).click();
    if(outcome!=='mapping-error')await page.getByRole('dialog',{name:'Не все документы распознаны'}).getByRole('button',{name:'Продолжить',exact:true}).click();
    await answerQuestions(page);
    await reviewHeading(page).waitFor();
    await expect(page.getByText('Проверочная конечная ошибка обработки.',{exact:true})).toBeVisible();
    const field=page.locator('[data-address="graph/8/_"] textarea');await field.fill('Ручной получатель после ошибки');await field.blur();await expect(field).toHaveValue('Ручной получатель после ошибки');await expect(await calculateButton(page)).toBeDisabled();
    await expect(page.locator('.notice.progress')).toHaveCount(0);
  } finally {await browser.close();await server.stop();}
});

test('connection recovery preserves the batch and a late poll cannot replace its completed result',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});let release;
  try {
    const page=await newPage(browser);let starts=0;page.on('request',r=>{if(r.url().endsWith('/api/recognize'))starts++;});
    await page.goto(server.base);await open(page);await page.clock.install();await attach(page);
    await page.route('**/api/session',r=>r.abort('failed'),{times:1});await poll(page);await expect(page.locator('.session-connection')).toBeVisible();await expect(preloader(page)).toBeVisible();assert.equal(starts,1);
    const held=new Promise(r=>{release=r;});let captured;const capturedResponse=new Promise(r=>{captured=r;});
    await page.route('**/api/session',async route=>{const response=await route.fetch();const old=await response.json();captured();await held;try{await route.fulfill({json:old});}catch{/* The completed batch aborts this old polling request. */}},{times:1});
    await poll(page);await capturedResponse;await stage(page,'success');await page.getByRole('button',{name:'Проверить сессию',exact:true}).click();await documentsHeading(page).waitFor();
    release();await page.clock.runFor(3000);await expect(documentsHeading(page)).toBeVisible();await expect(page.locator('.session-connection')).toHaveCount(0);assert.equal(starts,1);
  } finally {release?.();await browser.close();await server.stop();}
});
