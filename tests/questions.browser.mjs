import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('«Вопросы» after the documents: answers open the graph tabs, «Неизвестно» is REVIEW, a document answer shows its source',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:2,unansweredFacts:true,cmrContainer:true});
    // Order of the tabs; the graph tabs are locked with a tooltip until the questions are answered.
    await expect(page.getByRole('tab')).toHaveText(['Документы','Вопросы','Участники','Перевозка','Товары','Стоимость и платежи','Расчёт и печать']);
    const parties=page.getByRole('tab',{name:'Участники'});
    await expect(parties).toBeDisabled();await expect(parties).toHaveAttribute('title','Ответьте на вопросы на вкладке «Вопросы»');
    await expect(page.getByRole('tab',{name:'Расчёт и печать'})).toBeDisabled();
    await openTab(page,'questions');
    const questions=page.locator('.questions-page');
    assert.deepEqual(await questions.locator('.graph-block h2, .graph-block .goods-head b').allTextContents(),['По декларации','Товар 1','Товар 2','Таможенная стоимость (ДТС)']);
    // The container number of the CMR answers the first question: «Из документов» with the source button and the file.
    const container=page.locator('[data-question="container"]');
    await expect(container.getByRole('radio',{name:'в контейнере'})).toBeChecked();await expect(container.locator('.value-status')).toHaveText('Из документов');
    await expect(container).toContainText('графы 19, 31');
    await container.getByRole('button',{name:/^Источник ответа/}).click();
    await expect(page.getByRole('dialog',{name:/^Источник ответа/}).getByRole('link',{name:'CMR'})).toHaveAttribute('href',/^\/api\/documents\/[0-9a-f]{32}\/file$/);
    await page.keyboard.press('Escape');
    // DTS: «Нет» by default; 7b and 7c are grey until «Да» in 7a.
    const dts7a=page.locator('[data-question="dtsRelatedParties"]');const dts7b=page.locator('[data-question="dtsRelationInfluence"]');
    await expect(dts7a.getByRole('radio',{name:'Нет'})).toBeChecked();await expect(dts7a.locator('.value-status')).toHaveText('По умолчанию');
    await expect(dts7b).toBeDisabled();await expect(dts7b).toHaveAttribute('title','Доступно при ответе «Да» на вопрос 7а');
    await expect(page.getByText('Вопросов без ответа: 4')).toBeVisible();
    // A goods question belongs to its item only.
    await page.locator('[data-question="quota:goods-1"]').getByRole('radio',{name:'Неизвестно'}).check();
    await expect(page.locator('[data-question="quota:goods-2"] input:checked')).toHaveCount(0);
    for(const [key,answer] of [['delay','нет'],['paid','Нет'],['quota:goods-2','Нет']])await page.locator(`[data-question="${key}"]`).getByRole('radio',{name:answer,exact:true}).check();
    // «Неизвестно» is an answer: the graph tabs open together; graph 39 of goods 1 is REVIEW and the calculation stays closed.
    await expect(parties).toBeEnabled();for(const name of ['Перевозка','Товары','Стоимость и платежи'])await expect(page.getByRole('tab',{name})).toBeEnabled();
    await expect(page.getByRole('tab',{name:'Вопросы'})).toHaveAttribute('data-state','ok');
    await expect(page.getByRole('tab',{name:'Расчёт и печать'})).toBeDisabled();
    await openTab(page,'goods');
    await expect(page.locator('#goods-block-goods-1 [id^="graph-39"] .fact-answer')).toContainText('Неизвестно');
    await expect(page.locator('#notifications')).toContainText('Квота на товар: ответ «Неизвестно»');
    // The answer is changed on «Вопросы» only: the link in graph 39 leads there.
    await page.locator('#goods-block-goods-1 [id^="graph-39"]').getByRole('button',{name:'Изменить на вкладке «Вопросы»'}).click();
    await expect(page.locator('[data-question="quota:goods-1"]')).toBeFocused();
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});

test('an answer that excludes filled graphs asks in a Modal: container → «без контейнера»',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page,{goodsCount:1,cmrContainer:true});
    await openTab(page,'questions');const container=page.locator('[data-question="container"]');
    await expect(container.getByRole('radio',{name:'в контейнере'})).toBeChecked();
    await container.getByRole('radio',{name:'без контейнера'}).click();
    const ask=page.getByRole('dialog',{name:'Изменить ответ?'});await expect(ask).toContainText('Графа 19');await expect(ask).toContainText('Графа 31');
    await ask.getByRole('button',{name:'Отмена'}).click();await expect(ask).toHaveCount(0);
    await expect(container.getByRole('radio',{name:'в контейнере'})).toBeChecked();assert.deepEqual((await draft(page)).declaration.containerNumbers,['MSKU1234565']);
    await container.getByRole('radio',{name:'без контейнера'}).click();await ask.getByRole('button',{name:'Изменить ответ'}).click();
    await expect(container.getByRole('radio',{name:'без контейнера'})).toBeChecked();await expect(container.locator('.value-status')).toHaveText('Введено вручную');
    await expect.poll(async()=>(await draft(page)).declaration.containerNumbers).toEqual([]);
    await openTab(page,'transport');await expect(page.locator('#graph-19 .fact-answer')).toContainText('без контейнера');
  }finally{await browser.close();await server.stop();}
});
