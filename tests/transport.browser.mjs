import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);
async function pick(page,input,text,option){await input.click();await input.fill(text);await page.getByRole('option',{name:option}).first().click();}

test('«Перевозка»: 15/15а and 17/17а are one country lookup each, 29 is a customs office lookup with more points, hints of 6 and 16',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    await openTab(page,'transport');
    // 5.2: one row per pair; no separate 15а / 17а rows.
    await expect(page.locator('#graph-15 .graph-number')).toHaveText('Графа 15/15а');
    await expect(page.locator('#graph-17 .graph-number')).toHaveText('Графа 17/17а');
    await expect(page.locator('#graph-15a')).toHaveCount(0);await expect(page.locator('#graph-17a')).toHaveCount(0);
    await pick(page,page.locator('#graph-15').getByRole('combobox'),'Турц',/^TR/);
    await expect.poll(async()=>(await draft(page)).declaration.dispatchCountry).toBe('TR');
    // Graph 17 is no longer fixed to KZ: the user may choose another country (RULE-17-01 default stays KZ).
    await pick(page,page.locator('#graph-17').getByRole('combobox'),'Кыргыз',/^KG/);
    await expect.poll(async()=>(await draft(page)).declaration.destinationCountry).toBe('KG');
    // 5.6: graph 29 is a lookup of the customs offices; «+ Добавить пункт» adds a second point.
    const office=page.locator('#graph-29');
    await pick(page,office.getByRole('combobox').first(),'55301',/^55301 — /);
    await expect.poll(async()=>(await draft(page)).declaration.borderOfficeCode).toBe('55301');
    await office.getByRole('button',{name:'+ Добавить пункт'}).click();
    await pick(page,office.getByRole('combobox').nth(1),'50404',/^50404 — /);
    await expect.poll(async()=>(await draft(page)).graphTexts['graph/29/_'].value.split('\n').map(line=>line.split(';')[0])).toEqual(['55301','50404']);
    await office.getByRole('button',{name:'Удалить пункт 2'}).click();
    await expect.poll(async()=>(await draft(page)).graphTexts['graph/29/_'].value.split('\n').length).toBe(1);
    // 5.8: the hint of graph 6.
    await expect(page.locator('#graph-6 .graph-hint')).toHaveText('0 — для груза навалом, насыпью или наливом');
    // Graph 16 before the goods give an origin: «Ожидает данные товаров» (DT-16 §8).
    await page.route('**/api/session',async route=>{const response=await route.fetch();const s=await response.json();for(const row of s.graphProjection.graphs)if(row.id==='16')row.displayValue=null;for(const item of s.graphProjection.editors)if(item.graphId==='16')item.value=null;await route.fulfill({response,json:s});});
    await page.reload();await openTab(page,'transport');
    await expect(page.locator('#graph-16 .graph-country-name')).toHaveValue('Ожидает данные товаров');
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});

test('«Перевозка»: 18/26 and 21/25 are vehicle records with the country and mode lookups in the row (UI-06)',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    await openTab(page,'transport');
    await expect(page.locator('#graph-18 .graph-number')).toHaveText('Графа 18/26');
    await expect(page.locator('#graph-21 .graph-number')).toHaveText('Графа 21/25');
    await expect(page.locator('#graph-26')).toHaveCount(0);await expect(page.locator('#graph-25')).toHaveCount(0);
    const arrival=page.locator('#graph-18');
    // The records are under the pencil (DT-18 §8): the fixture has one record; change its number, add a trailer with «+», save.
    const numbers=arrival.locator('input.vehicle-number');const pencil=arrival.getByRole('button',{name:'Изменить графы 18 и 26'});
    await expect(numbers).toHaveCount(0);await pencil.click();
    await expect(numbers).toHaveCount(1);
    await numbers.first().fill('944AKU11');
    await arrival.getByRole('button',{name:'Добавить: Транспортные средства'}).click();
    await numbers.last().fill('994AQQ11');
    const role=arrival.getByRole('combobox',{name:/^Роль ТС/}).last();
    if(await role.count())await role.selectOption('trailer');
    await arrival.getByRole('button',{name:'Сохранить'}).click();
    await expect.poll(async()=>(await draft(page)).graphTexts['graph/18/_']?.value).toMatch(/^2:944AKU11\/994AQQ11/);
    await expect(arrival.locator('.graph-readonly')).toHaveValue(/^2:944AKU11\/994AQQ11.* · 26 = /);
    await pencil.click();await arrival.getByRole('button',{name:'Удалить: 994AQQ11'}).click();
    await page.getByRole('dialog').getByRole('button',{name:'Удалить'}).click();await arrival.getByRole('button',{name:'Сохранить'}).click();
    await expect.poll(async()=>(await draft(page)).transports.find(row=>row.stage==='arrival').registration).toBe('944AKU11');
    // Graph 21 has no trailer role.
    await page.locator('#graph-21').getByRole('button',{name:'Изменить графы 21 и 25'}).click();await expect(page.locator('#graph-21 input.vehicle-number')).toHaveCount(1);
    await expect(page.locator('#graph-21').getByRole('combobox',{name:/^Роль ТС/})).toHaveCount(0);
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});

test('«Перевозка»: graph 30 card greys the requisites the kind of place does not use (DT-30 §8, UI-04)',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1});
    await openTab(page,'transport');
    const card=page.locator('#graph-30');
    await card.getByRole('button',{name:'Изменить графу 30'}).click();
    const row=label=>card.locator('.field-row',{hasText:label});
    // Kind 11 (fixture): the certificate is shown, the address and the vehicles are hidden.
    await expect(row('Реестровый номер места хранения')).toHaveCount(1);
    await expect(row('Адрес местонахождения товаров')).toHaveCount(0);
    await expect(row('Номера транспортных средств хранения')).toHaveCount(0);
    // Choosing 99 in the open card opens the address at once, before saving.
    await pick(page,card.getByRole('combobox',{name:/^Код местонахождения/}),'99',/^99/);
    await expect(row('Адрес местонахождения товаров')).toHaveCount(1);
    await card.getByRole('textbox',{name:'Адрес местонахождения товаров'}).fill('г. Алматы, ул. Складская, 1');
    await card.getByRole('button',{name:'Сохранить',exact:true}).click();
    await expect(card.locator('input[aria-label="Графа 30: значение"]')).toHaveValue(/^99, .*г\. Алматы, ул\. Складская, 1/);
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
