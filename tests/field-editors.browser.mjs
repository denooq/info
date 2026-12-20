import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {chooseTnved,tnvedValue} from './support/tnved.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body={goodsCount:1}){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async b=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(b)});if(!response.ok)throw Error(await response.text());},body);await page.reload();await page.locator('#graph-2').waitFor();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);
async function withPage(run,body){
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await seed(page,body);await run(page);assert.deepEqual(errors,[]);}
  finally{await browser.close();await server.stop();}
}

test('graph 18 records "944AKU11" + trailer "994AQQ11" give "2:944AKU11/994AQQ11, KZ" and "1:944AKU11, KZ" in graph 21',()=>withPage(async page=>{
  await openTab(page,'transport');
  const g18=page.locator('#graph-18');const numbers=g18.locator('input.vehicle-number');
  await numbers.first().fill('944AKU11');await numbers.first().blur();
  await expect.poll(async()=>(await draft(page)).transports.find(t=>t.stage==='arrival').registration).toBe('944AKU11');
  await g18.getByRole('button',{name:'Добавить: Транспортные средства'}).click();
  await numbers.last().fill('994AQQ11');await g18.getByRole('combobox',{name:/^Роль ТС/}).last().selectOption('trailer');
  await expect(g18.locator('.graph-readonly')).toHaveValue(/^2:944AKU11\/994AQQ11, KZ · 26 = /);
  await expect(page.locator('#graph-21 .graph-readonly')).toHaveValue(/^1:944AKU11, KZ · 25 = /);
  const arrival=(await draft(page)).transports.find(t=>t.stage==='arrival');
  assert.equal(arrival.registration,'944AKU11/994AQQ11');
}));

test('graph 41 offers the other allowed unit in the pencil editor; the change clears the quantity',()=>withPage(async page=>{
  await openTab(page,'goods');
  await chooseTnved(page,'goods-1','3702319100');
  const quantity=page.locator('#graph-41 [data-address$="/additionalQuantity"] textarea');
  const value=page.locator('#graph-41 input[aria-label="Графа 41: значение"]');
  await expect(value).toHaveValue(/\/796$/);
  const editor=page.locator('#graph-41');const save=()=>editor.getByRole('button',{name:'Сохранить',exact:true}).click();
  await editor.getByRole('button',{name:'Изменить графу 41'}).click();
  await quantity.fill('100');await quantity.blur();await save();
  await expect(value).toHaveValue('100.000000/ШТ./796');
  await editor.getByRole('button',{name:'Изменить графу 41'}).click();
  // No extra captions: the unit and the graph text are only in the locked field.
  await expect(page.locator('#graph-41 .unit-label')).toHaveCount(0);await expect(page.locator('#graph-41 .compact-meta')).toHaveCount(0);
  await page.locator('#graph-41').getByRole('button',{name:'Другая единица графы 41'}).click();
  const dialog=page.getByRole('dialog',{name:'Другая единица графы 41'});
  await expect(dialog).toContainText('Допустимая единица ТН ВЭД');
  await dialog.locator('tr',{hasText:'006'}).locator('button.source-pick').click();await save();
  await expect(value).toHaveValue(/\/006$/);await editor.getByRole('button',{name:'Изменить графу 41'}).click();
  await expect(quantity).toHaveValue('');
  const goods=(await draft(page)).goods[0];
  assert.equal(goods.additionalUnit,'006');assert.equal(goods.additionalQuantity,null);
}));

async function pick(scope,address,text){const box=scope.locator(`[data-address="${address}"] input[role="combobox"]`);await box.fill(text);await scope.page().getByRole('option',{name:new RegExp('^'+text)}).first().click();}
async function type(scope,address,text){const box=scope.locator(`[data-address="${address}"] textarea, [data-address="${address}"] input:not([role="combobox"])`).first();await box.fill(text);await box.blur();}
async function openWindow(page,id){const value=page.locator(`#${id} input[aria-label$=": значение"]`);const button=page.locator(`#${id}`).getByRole('button',{name:/^Изменить графу/});if(await button.count())await button.click();return value;}

test('graphs 20, 30 and 36 are edited with the pencil, saved as a whole with «Сохранить» and composed into the graph text',()=>withPage(async page=>{
  await openTab(page,'costs');
  let value=await openWindow(page,'graph-20');let dialog=page.getByRole('group',{name:'Графа 20'});const before=await value.inputValue();
  // «Отмена» drops the edits: nothing is saved.
  await pick(dialog,'declaration/_/deliveryCode','CPT');await type(dialog,'declaration/_/deliveryPlace','АЛМАТЫ');
  await dialog.getByRole('button',{name:'Отмена',exact:true}).click();await expect(dialog).toHaveCount(0);await expect(value).toHaveValue(before);
  assert.notEqual((await draft(page)).declaration.deliveryPlace,'АЛМАТЫ');
  value=await openWindow(page,'graph-20');dialog=page.getByRole('group',{name:'Графа 20'});
  await pick(dialog,'declaration/_/deliveryCode','CPT');await type(dialog,'declaration/_/deliveryPlace','АЛМАТЫ');
  await expect(value).toHaveValue(before);await dialog.getByRole('button',{name:'Сохранить',exact:true}).click();
  await expect(value).toHaveValue('CPT АЛМАТЫ');
  await openTab(page,'transport');
  value=await openWindow(page,'graph-30');dialog=page.getByRole('group',{name:'Графа 30'});
  await pick(dialog,'declaration/_/locationCode','11');await pick(dialog,'declaration/_/locationOfficeCode','55400');await type(dialog,'declaration/_/locationRegistration','KZ05VSY00003769');
  await dialog.getByRole('button',{name:'Сохранить',exact:true}).click();await expect(value).toHaveValue('11, 55400, KZ05VSY00003769');
  await openTab(page,'goods');
  value=await openWindow(page,'graph-36');dialog=page.getByRole('group',{name:'Графа 36'});
  for(const [key,code] of [['preferenceFee','ОО'],['preferenceDuty','ОО'],['preferenceExcise','Z'],['preferenceVat','ОО']])await pick(dialog,`goods/goods-1/${key}`,code);
  await dialog.getByRole('button',{name:'Сохранить',exact:true}).click();await expect(value).toHaveValue('ООООZОО');
}));

test('graph 32 is the goods number in the header; graph 39 asks the quota of its goods item, graph B shows the answer «Нет» of «Вопросы»',()=>withPage(async page=>{
  await openTab(page,'goods');
  const second=page.locator('article.goods-block').nth(1);
  await expect(second.locator('.goods-head')).toContainText('Товар 2');
  await expect(page.locator('[id^="graph-32"]')).toHaveCount(0);
  await expect(page.locator('#graph-39 [data-question="quota:goods-1"] select')).toHaveValue('no');
  const goods=(await draft(page)).goods;assert.equal(goods[1].ordinal,2);
  await openTab(page,'costs');
  await expect(page.locator('#section-payment .fact-answer').first()).toContainText('Подтверждение уплаты: Нет');
  // Graph 48 (7.6): the deferral answer and a grey graph 48 without a deferral.
  await expect(page.locator('#section-payment .fact-answer').nth(1)).toContainText('Отсрочка или рассрочка: нет');
  await expect(page.locator('#graph-48 .conditional-field.is-unavailable')).toHaveAttribute('title','Доступно при решении об отсрочке в графе 44');
},{goodsCount:2}));

test('containers: graph 19 rows on "Перевозка" set 0/1; goods tick one or several containers in block 3 of graph 31',()=>withPage(async page=>{
  const blockOf=id=>page.locator(`#goods-block-${id} .block-container`);
  const openContainers=async id=>{const button=blockOf(id).getByRole('button',{name:'Изменить блок «Контейнер»'});if(await button.count())await button.click();};
  await openTab(page,'goods');
  await expect(blockOf('goods-1').locator('input.graph-readonly')).toHaveValue('товар перевозится без контейнера либо сведения отсутствуют');
  await openTab(page,'transport');
  const graph19=page.locator('#graph-19');const value=graph19.locator('input[aria-label="Графа 19: значение"]');
  await expect(value).toHaveValue(/^0 — товар перевозится без контейнера/);
  // DT-19 §8: without «в контейнере» the group is grey; the flag changes only on «Вопросы».
  await expect(graph19.locator('fieldset.conditional-field')).toHaveAttribute('title','Доступно, если на вопрос о контейнере ответ «Да»');
  await expect(graph19.getByRole('button',{name:'Добавить: Контейнеры'})).toBeDisabled();
  await graph19.getByRole('button',{name:'Изменить на вкладке «Вопросы»'}).click();
  await page.locator('[data-question="container"] select').selectOption('yes');
  await expect.poll(async()=>(await draft(page)).facts.container?.value).toBe('yes');
  await openTab(page,'transport');
  await expect(value).toHaveValue(/^1 — товар перевозится в контейнере/);
  const add=async number=>{await graph19.getByRole('button',{name:'Добавить: Контейнеры'}).click();const box=graph19.getByRole('textbox',{name:'Номер контейнера'}).last();await expect(box).toHaveValue('');await box.fill(number);await box.blur();await expect.poll(async()=>(await draft(page)).declaration.containerNumbers).toContain(number);};
  await add('MSKU1234567');
  await expect(value).toHaveValue(/^1 — товар перевозится в контейнере/);
  await openTab(page,'goods');await openContainers('goods-1');
  const picker=page.locator('[data-address="goods/goods-1/containerNumbers"]').first();
  await expect(picker.getByRole('checkbox',{name:'MSKU1234567'})).toBeChecked();
  await openTab(page,'transport');
  await add('TGHU7654321');
  await openTab(page,'goods');await openContainers('goods-1');await openContainers('goods-2');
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
  // The load of a container shared by two goods items is 2 (part of the container).
  await expect.poll(async()=>(await draft(page)).goods[1].containerLoads).toEqual(['TGHU7654321:2']);
  // «Тип и размер» is one lookup over containers_31: a typed ISO code fills the three codes.
  await openTab(page,'transport');
  const sizeType=graph19.getByRole('combobox').first();
  await sizeType.click();await sizeType.fill('45G1');await page.getByRole('option',{name:/^45G1 — /}).first().click();
  await expect.poll(async()=>{const row=(await draft(page)).containers[0];return [row.lengthCode,row.sizeCode,row.typeCode];}).toEqual(['4','5','G1']);
  // Removing a filled record asks in a Modal (UI-06).
  for(const number of ['MSKU1234567','TGHU7654321']){await graph19.getByRole('button',{name:`Удалить: контейнер ${number}`}).click();await page.getByRole('dialog').getByRole('button',{name:'Удалить'}).click();}
  await expect.poll(async()=>(await draft(page)).containers.length).toBe(0);
},{goodsCount:2}));

test('graph 31 shows the blocks «Описание», «Упаковка», «Контейнер» top to bottom; the pencil opens the block fields',()=>withPage(async page=>{
  await openTab(page,'goods');
  const graph=page.locator('#goods-block-goods-1 [id^="graph-31"]');
  await expect(graph.locator('.block-title')).toHaveText(['Описание','Упаковка','Контейнер','Марки и маркировка']);
  await expect(page.getByText('Состав товара')).toHaveCount(0);
  const pencil=graph.getByRole('button',{name:'Изменить блок «Упаковка»'});
  await expect(pencil).toBeVisible();
  const box=await pencil.boundingBox();const field=await graph.locator('input[aria-label="Упаковка (графа 31): значение"]').boundingBox();
  assert.ok(box.x>field.x&&box.x+box.width<=field.x+field.width+1,'The pencil sits inside the field');
  await pencil.click();
  await expect(graph.getByRole('group',{name:'Упаковка (графа 31)'})).toBeVisible();
  await expect(graph.getByRole('button',{name:'Добавить: Упаковка'})).toBeVisible();
}));

test('an empty graph 29 colours the transport tab orange',()=>withPage(async page=>{
  const tab=page.locator('.dt-tab[data-state]',{hasText:'Перевозка'});
  await openTab(page,'transport');await expect(tab).toHaveAttribute('data-state','ok');
  // The same session with graph 29 empty and no validation message for it.
  await page.route('**/api/session',async route=>{const response=await route.fetch();const s=await response.json();for(const item of s.graphProjection.editors)if(item.graphId==='29'){item.value=null;item.status='missing';}await route.fulfill({response,json:s});});
  await page.reload();await expect(tab).toHaveAttribute('data-state','wait');
}));

test('the document values of a field inside a graph 31 block open right under that field, across its label and input',()=>withPage(async page=>{
  await page.route('**/api/session',async route=>{const response=await route.fetch();const s=await response.json();
    s.candidates={...(s.candidates??{}),'fm-test-purpose':{id:'fm-test-purpose',address:'goods/goods-1/purpose',fieldId:'goods.purpose',entityId:'goods-1',value:'для экскаватора',unit:null,valid:false,issues:['Цитата не найдена в тексте документа.'],evidenceIds:['fm-ev-test'],rank:1}};
    s.evidence={...(s.evidence??{}),'fm-ev-test':{documentId:'doc-1',documentName:'04021-инвойс.pdf',page:1,quote:'PURPOSE | для экскаватора',kind:'document'}};
    await route.fulfill({response,json:s});});
  await page.reload();await openTab(page,'goods');
  const graph=page.locator('#goods-block-goods-1 [id^="graph-31"]');
  await graph.getByRole('button',{name:'Изменить блок «Описание»'}).click();
  const row=graph.locator('[data-address="goods/goods-1/purpose"]');
  await row.getByRole('button',{name:'Источники значения'}).click();
  const panel=row.locator('.source-panel');
  await expect(panel).toBeVisible();
  const box=await panel.boundingBox();const label=await row.locator('label').first().boundingBox();const input=await row.locator('.field-input').boundingBox();
  assert.ok(Math.abs(box.x-label.x)<=2,'The panel starts at the field label');
  assert.ok(Math.abs(box.x+box.width-(input.x+input.width))<=2,'The panel ends with the field input');
  assert.ok(box.y>=input.y+input.height,'The panel is under the field');
}));

test('graph 31 packaging: «Без упаковки» by default; ticked kinds open sections; unticking a kind with rows asks first',()=>withPage(async page=>{
  await openTab(page,'goods');
  const graph=page.locator('#goods-block-goods-1 [id^="graph-31"]');
  const value=graph.locator('input[aria-label="Упаковка (графа 31): значение"]');
  await expect(value).toHaveValue('1 БЕЗ УПАКОВКИ');
  await graph.getByRole('button',{name:'Изменить блок «Упаковка»'}).click();
  const kinds=graph.locator('#packaging-kinds-goods-1');
  await expect(kinds).toHaveText('Без упаковки');
  await expect(graph.locator('.package-section')).toHaveCount(0);
  await expect(graph.getByText('Частично занятые места')).toHaveCount(0);
  // The list has a search and ticks; «Упаковка» and «Поддон» clear «Без упаковки».
  await kinds.click();
  const list=graph.getByRole('group',{name:'Вид упаковки'});
  await expect(graph.getByRole('textbox',{name:'Поиск: Вид упаковки'})).toBeVisible();
  await list.getByRole('checkbox',{name:'Упаковка'}).click();
  await expect.poll(async()=>(await draft(page)).goods[0].packageKinds).toEqual(['package']);
  await expect(list.getByRole('checkbox',{name:'Без упаковки'})).not.toBeChecked();
  await list.getByRole('checkbox',{name:'Поддон'}).click();
  await expect.poll(async()=>(await draft(page)).goods[0].packageKinds).toEqual(['package','pallet']);
  await page.keyboard.press('Escape');
  await expect(list).toHaveCount(0);
  await expect(kinds).toHaveText('УпаковкаПоддон');
  await expect(graph.locator('.package-section')).toHaveCount(2);
  await expect(graph.getByRole('region',{name:'Тара'})).toHaveCount(0);
  // A ticked kind without rows is an error until «+» adds a row.
  const pallet=graph.getByRole('region',{name:'Поддон'});
  await expect(pallet).toContainText('Добавьте упаковку: нажмите «+» или снимите отметку.');
  await pallet.getByRole('button',{name:'Добавить: Поддон'}).click();
  await expect.poll(async()=>(await draft(page)).packages.filter(row=>row.kind==='pallet').length).toBe(1);
  await expect(pallet.locator('.package-row')).toHaveCount(1);
  // UI-06: an empty row goes at once with «×»; a filled row asks «Удалить запись?» first.
  await pallet.getByRole('button',{name:'Добавить: Поддон'}).click();await expect(pallet.locator('.package-row')).toHaveCount(2);await expect(pallet.locator('.package-count')).toHaveText('2');
  await pallet.locator('.package-row').last().getByRole('button',{name:/^Удалить:/}).click();await expect(pallet.locator('.package-row')).toHaveCount(1);
  await expect(page.getByRole('dialog',{name:'Удалить запись?'})).toHaveCount(0);
  const quantity=pallet.locator('.package-row').first().locator('[data-address$="/quantity"] textarea');await quantity.fill('3');await quantity.blur();
  await expect.poll(async()=>(await draft(page)).packages.find(row=>row.kind==='pallet')?.quantity).not.toBeNull();
  await pallet.locator('.package-row').first().getByRole('button',{name:/^Удалить:/}).click();
  const askRow=page.getByRole('dialog',{name:'Удалить запись?'});await expect(askRow).toContainText('Поддон');
  await askRow.getByRole('button',{name:'Отмена'}).click();await expect(askRow).toHaveCount(0);await expect(pallet.locator('.package-row')).toHaveCount(1);
  // Unticking «Поддон» with a row asks in a Modal; «Отмена» keeps it, «Удалить» deletes the row and closes the section.
  const ask=page.getByRole('dialog',{name:'Удалить строки упаковки?'});const tick=async()=>{if(await graph.getByRole('group',{name:'Вид упаковки'}).count()===0)await kinds.click();await graph.getByRole('group',{name:'Вид упаковки'}).getByRole('checkbox',{name:'Поддон'}).click();};
  await tick();
  await expect(ask).toContainText('Поддон');await expect(ask.getByRole('button',{name:'Удалить'})).toBeFocused();
  await ask.getByRole('button',{name:'Отмена'}).click();await expect(ask).toHaveCount(0);
  assert.equal((await draft(page)).packages.filter(row=>row.kind==='pallet').length,1);
  await expect(graph.getByRole('region',{name:'Поддон'})).toHaveCount(1);
  await tick();await page.keyboard.press('Escape');await expect(ask).toHaveCount(0);
  assert.equal((await draft(page)).packages.filter(row=>row.kind==='pallet').length,1);
  await tick();await ask.getByRole('button',{name:'Удалить'}).click();
  await expect.poll(async()=>(await draft(page)).packages.filter(row=>row.kind==='pallet').length).toBe(0);
  await expect(graph.getByRole('region',{name:'Поддон'})).toHaveCount(0);
  // «Без упаковки» again: the places and the words.
  if(await graph.getByRole('group',{name:'Вид упаковки'}).count()===0)await kinds.click();
  await graph.getByRole('group',{name:'Вид упаковки'}).getByRole('checkbox',{name:'Без упаковки'}).click();
  await expect(value).toHaveValue('1 БЕЗ УПАКОВКИ');
},{goodsCount:1,noPackages:true}));
