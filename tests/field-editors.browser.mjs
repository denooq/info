import {test} from 'node:test';
import assert from 'node:assert/strict';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body={goodsCount:1}){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async b=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(b)});if(!response.ok)throw Error(await response.text());},body);await page.reload();await page.locator('#graph-2').waitFor();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);
async function withPage(run,body){
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{const page=await browser.newPage({baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await seed(page,body);await run(page);assert.deepEqual(errors,[]);}
  finally{await browser.close();await server.stop();}
}

test('graph 18 is one field: "2:944AKU11/994AQQ11, KZ" gives "1:944AKU11, KZ" in graph 21',()=>withPage(async page=>{
  await openTab(page,'transport');
  const g18=page.locator('[data-address="graph/18/_"] textarea');
  await g18.fill('944AKU11/994AQQ11, KZ');await g18.blur();
  await expect(g18).toHaveValue('2:944AKU11/994AQQ11, KZ');
  await expect(page.locator('[data-address="graph/21/_"] textarea')).toHaveValue('1:944AKU11, KZ');
  const arrival=(await draft(page)).transports.find(t=>t.stage==='arrival');
  assert.equal(arrival.registration,'944AKU11/994AQQ11');
}));

test('graph 41 offers the other allowed unit in the arrow window; the change clears the quantity',()=>withPage(async page=>{
  await openTab(page,'goods');
  const code=page.locator('[data-address="goods/goods-1/commodityCode"] textarea');await code.fill('3702319100');await code.blur();
  const quantity=page.locator('#graph-41 [data-address$="/additionalQuantity"] textarea');
  await expect(page.locator('#graph-41 .unit-label')).toContainText('796');
  await quantity.fill('100');await quantity.blur();
  await expect(page.locator('#graph-41 .compact-meta')).toContainText('100.000000/ШТ./796');
  await page.locator('#graph-41').getByRole('button',{name:'Единицы графы 41'}).click();
  const dialog=page.getByRole('dialog',{name:'Единицы графы 41'});
  await expect(dialog).toContainText('Допустимая единица ТН ВЭД');
  await dialog.locator('tr',{hasText:'006'}).locator('button.source-pick').click();
  await expect(page.locator('#graph-41 .unit-label')).toContainText('006');
  await expect(quantity).toHaveValue('');
  const goods=(await draft(page)).goods[0];
  assert.equal(goods.additionalUnit,'006');assert.equal(goods.additionalQuantity,null);
}));

async function pick(scope,address,text){const box=scope.locator(`[data-address="${address}"] input[role="combobox"]`);await box.fill(text);await scope.page().getByRole('option',{name:new RegExp('^'+text)}).first().click();}
async function type(scope,address,text){const box=scope.locator(`[data-address="${address}"] textarea, [data-address="${address}"] input:not([role="combobox"])`).first();await box.fill(text);await box.blur();}
async function openWindow(page,id){const value=page.locator(`#${id} input[aria-label$=": значение"]`);const button=page.locator(`#${id}`).getByRole('button',{name:'Изменить'});if(await button.count())await button.click();return value;}

test('graphs 20, 30 and 36 are edited in their windows and composed into the graph text',()=>withPage(async page=>{
  await openTab(page,'costs');
  let value=await openWindow(page,'graph-20');let dialog=page.getByRole('dialog',{name:'Графа 20'});
  await pick(dialog,'declaration/_/deliveryCode','CPT');await type(dialog,'declaration/_/deliveryPlace','АЛМАТЫ');
  await expect(value).toHaveValue('CPT АЛМАТЫ');
  await openTab(page,'transport');
  value=await openWindow(page,'graph-30');dialog=page.getByRole('dialog',{name:'Графа 30'});
  await pick(dialog,'declaration/_/locationCode','11');await pick(dialog,'declaration/_/locationOfficeCode','55400');await type(dialog,'declaration/_/locationRegistration','KZ05VSY00003769');
  await expect(value).toHaveValue('11, 55400, KZ05VSY00003769');
  await openTab(page,'goods');
  value=await openWindow(page,'graph-36');dialog=page.getByRole('dialog',{name:'Графа 36'});
  for(const [key,code] of [['preferenceFee','ОО'],['preferenceDuty','ОО'],['preferenceExcise','Z'],['preferenceVat','ОО']])await pick(dialog,`goods/goods-1/${key}`,code);
  await expect(value).toHaveValue('ООООZОО');
}));

test('graph 32 is the goods number in the header; graph 39 says "Нет"; graph B toggle is "Нет"',()=>withPage(async page=>{
  await openTab(page,'goods');
  const second=page.locator('article.goods-block').nth(1);
  await expect(second.locator('.goods-head')).toContainText('Товар 2');
  await expect(page.locator('[id^="graph-32"]')).toHaveCount(0);
  await expect(page.locator('#graph-39 [data-address="goods/goods-1/hasQuota"] select')).toHaveValue('no');
  const goods=(await draft(page)).goods;assert.equal(goods[1].ordinal,2);
  await openTab(page,'costs');
  await expect(page.locator('[data-address="declaration/_/paymentFactsAvailable"] select')).toHaveValue('no');
},{goodsCount:2}));

test('containers: the shipment list on "Перевозка" sets graph 19; goods pick one or several containers',()=>withPage(async page=>{
  await openTab(page,'transport');
  const list=page.locator('#graph-19 [data-address="declaration/_/containerNumbers"] textarea');
  await list.fill('MSKU1234567');await list.blur();
  await expect(page.locator('#graph-19 .compact-meta')).toContainText('Графа 19: 1');
  await openTab(page,'goods');
  const picker=page.locator('[data-address="goods/goods-1/containerNumbers"]').first();
  await expect(picker.getByRole('checkbox',{name:'MSKU1234567'})).toBeChecked();
  await openTab(page,'transport');
  await list.fill('MSKU1234567\nTGHU7654321');await list.blur();
  await openTab(page,'goods');
  const second=page.locator('[data-address="goods/goods-2/containerNumbers"]').first();
  await expect(second.getByRole('checkbox',{name:'MSKU1234567'})).toBeChecked();
  await second.getByRole('checkbox',{name:'MSKU1234567'}).click();
  await expect(second).toHaveClass(/needs-review/);
  await second.getByRole('checkbox',{name:'TGHU7654321'}).click();
  await expect(second.getByRole('checkbox',{name:'TGHU7654321'})).toBeChecked();
  await picker.getByRole('checkbox',{name:'TGHU7654321'}).click();
  await expect(picker.getByRole('checkbox',{name:'TGHU7654321'})).toBeChecked();
  const goods=(await draft(page)).goods;
  assert.deepEqual(goods[0].containerNumbers,['MSKU1234567','TGHU7654321']);assert.deepEqual(goods[1].containerNumbers,['TGHU7654321']);
},{goodsCount:2}));
