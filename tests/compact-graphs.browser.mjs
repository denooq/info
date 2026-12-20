import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {calculateButton,massCard,openTab,pickSource,saveMass,toCalculation} from './support/tabs.mjs';import {chooseTnved,tnvedValue} from './support/tnved.mjs';


async function seed(page,count=2){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async n=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({goodsCount:n})});if(!response.ok)throw Error(await response.text());},count);await page.reload();await page.locator('#graph-2').waitFor();}
const text=(page,graph)=>page.locator(`${graph} .graph-text-editor textarea`);

test('empty and unmatched goods and legacy source metadata do not crash review',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',error=>errors.push(error.message));await seed(page,1);
    await openTab(page,'goods');await page.getByRole('button',{name:'+ Добавить товар',exact:true}).click();
    const blocks=page.locator('article.goods-block');await expect(blocks).toHaveCount(2);await expect(blocks.last()).toHaveAttribute('aria-label','Товар 2');
    const id=(await blocks.last().getAttribute('id')).replace('goods-block-','');
    const code=tnvedValue(page,id);await expect(code).toHaveValue('');await expect(page.locator('#notifications')).toContainText('Укажите описание товара');
    // An empty description block of graph 31 is open at once; a filled one shows its text in the locked field.
    const description=page.locator(`[data-address="goods/${id}/description"] textarea`);await description.fill('неттакоготовара xyz123');await description.blur();
    await expect(page.locator('#notifications')).toContainText('Код по этому наименованию не найден');
    const locked=page.locator('#graph-31-goods-2 input[aria-label="Описание (графа 31): значение"]');
    await page.reload();await openTab(page,'goods');await expect(code).toHaveValue('');await expect(locked).toHaveValue(/^НЕТТАКОГОТОВАРА XYZ123/);
    // Older sessions can carry TN VED lookup information without a list of citations.
    for(const evidenceIds of [undefined,null]) {
      await page.route('**/api/session',async route=>{const response=await route.fetch();const s=await response.json();s.capabilities.nbkRates=false;for(const meta of Object.values(s.draft.fieldStates))meta.evidenceIds=evidenceIds;await route.fulfill({response,json:s});},{times:1});
      await page.reload();await openTab(page,'goods');await expect(code).toHaveValue('');await expect(locked).toHaveValue(/^НЕТТАКОГОТОВАРА XYZ123/);
    }
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});

test('graph rows keep one column at desktop mobile and enlarged zoom; sources open by click only',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page);
    async function geometry(){const boxes=await page.locator('.graph-block > .graph-row, .goods-block > .graph-row').evaluateAll(rows=>rows.map(e=>{const r=e.getBoundingClientRect();return [r.x,r.y,r.width,r.height];}));assert.ok(boxes.length>3);assert.ok(Math.max(...boxes.map(b=>b[2]))-Math.min(...boxes.map(b=>b[2]))<1);for(let i=1;i<boxes.length;i++)assert.ok(boxes[i][1]>=boxes[i-1][1]+boxes[i-1][3]-1);assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));}
    await geometry();await expect(page.locator('#graph-2 .graph-number')).toHaveText('Графа 2');await expect(page.locator('#graph-2 .graph-note')).toHaveText('он же продавец для ДТС');
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/candidates',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({count:1})});});await page.reload();
    await openTab(page,'goods');let mass=(await massCard(page)).locator('[data-address="goods/goods-1/grossMass"]');await expect(mass.locator('textarea')).toHaveValue('27860');
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/candidates',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({count:2})});});await page.reload();await openTab(page,'goods');
    const card=await massCard(page);mass=card.locator('[data-address="goods/goods-1/grossMass"]');
    const source=mass.getByRole('button',{name:'Источники значения'});const panel=page.getByRole('dialog',{name:'Источники значения'});
    await source.hover();await page.waitForTimeout(300);await expect(panel).toHaveCount(0);
    await source.click();await expect(panel).toBeVisible();await expect(panel.getByRole('columnheader',{name:'Документ',exact:true})).toBeVisible();await expect(panel).toContainText('26792 кг');await expect(panel).toContainText('27860 кг');
    const box=await panel.boundingBox();assert.ok(box.x>=0&&box.x+box.width<=1440);
    await page.keyboard.press('Escape');await expect(panel).toHaveCount(0);
    await massCard(page);await pickSource(mass,'27860 кг');await expect(mass.locator('textarea')).toHaveValue('27860');await saveMass(card);
    await expect(page.locator('#graph-35 input[aria-label="Графа 35: значение"]')).toHaveValue('27860,000 / 24480,000');await geometry();
    await page.setViewportSize({width:1366,height:900});await geometry();
    await page.locator('#graph-31').evaluate(el=>{el.querySelector('h3').textContent='Очень длинное название графы '.repeat(15);const p=document.createElement('p');p.textContent='Длинный текст и ошибка '.repeat(100);el.querySelector('.graph-value').append(p);});await geometry();
    await page.setViewportSize({width:390,height:844});await geometry();
    await page.evaluate(()=>document.documentElement.style.zoom='2');await geometry();
    await page.keyboard.press('Tab');assert.ok(await page.evaluate(()=>document.activeElement!==document.body));
  }finally{await browser.close();await server.stop();}
});

test('compact review uses one descriptive editor and controlled operands with a complete mandatory gate',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page,5);
    await expect(page.locator('#graph-2 textarea')).toHaveCount(1);await expect(page.locator('#graph-2 input, #graph-2 select')).toHaveCount(0);
    const sender=text(page,'#graph-2');await sender.fill('Ручной отправитель и полный адрес');await sender.blur();await page.reload();await expect(text(page,'#graph-2')).toHaveValue('Ручной отправитель и полный адрес');
    await openTab(page,'costs');
    // Graphs 22 and 23 show a summary; the currency, the total and the rates are under the pencil.
    await expect(page.locator('#graph-22 .graph-summary')).toContainText('сумма по счёту');await page.getByRole('button',{name:'Изменить графы 22 и 23'}).click();
    await expect(page.locator('#graph-22 [data-address="declaration/_/invoiceCurrency"] input[role="combobox"]')).toBeVisible();
    // An error of graph 22 is a Notification at the top right; a click on it moves the focus to the field (design system).
    const currency=page.locator('#graph-22 [data-address="declaration/_/invoiceCurrency"] input[role="combobox"]');
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();const r=await fetch('/api/draft',{method:'PATCH',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({revision:s.dataRevision,changes:[{fieldId:'declaration.invoiceCurrency',entityId:null,value:null}]})});if(!r.ok)throw Error(await r.text());});
    await page.reload();await openTab(page,'costs');
    const message=page.locator('#notifications [role="alert"]').filter({hasText:'Валюта инвойса'});await expect(message).toHaveCount(1);
    await page.locator('#graph-23 input[aria-label="Курс USD к KZT"]').focus();await message.locator('.notification-body').click();await expect(currency).toBeFocused();
    await currency.fill('USD');await page.getByRole('option',{name:/^USD/}).first().click();await page.locator('#graph-22').getByRole('button',{name:'Сохранить'}).click();await expect(message).toHaveCount(0);
    await page.getByRole('button',{name:'Изменить графы 22 и 23'}).click();await expect(page.locator('#graph-23 input[aria-label="Курс USD к KZT"]')).toBeVisible();await expect(page.locator('#graph-23').getByText('Кратность',{exact:true})).toHaveCount(0);
    // Graph 54 is filled automatically and is not shown (DT-54 §8).
    await expect(page.locator('#graph-54')).toHaveCount(0);
    await openTab(page,'goods');await expect(page.locator('article.goods-block')).toHaveCount(5);
    const card2=await massCard(page,2);await card2.locator('[data-address="goods/goods-2/netMass"] textarea').fill('24000');await saveMass(card2);
    await expect(card2.locator('input[aria-label="Графа 35: значение"]')).toHaveValue(/ \/ 24000,000$/);
    await expect(page.locator('#graph-35 input[aria-label="Графа 35: значение"]')).toHaveValue(/ \/ 24480,000$/);
    await chooseTnved(page,'goods-1','3702319100');
    // Graph 41 is a locked field «количество/единица/код»; the pencil opens the quantity.
    await expect(page.locator('#graph-41 input[aria-label="Графа 41: значение"]')).toHaveValue(/\/796$/);
    await page.locator('#graph-41').getByRole('button',{name:'Изменить графу 41'}).click();
    await expect(page.locator('#graph-41 [data-address$="/additionalQuantity"] textarea')).toBeVisible();await expect(page.locator('#graph-41 [data-address$="/secondaryAdditionalQuantity"]')).toHaveCount(0);
    await chooseTnved(page,'goods-1','2915310000');await expect(page.locator('#graph-41 [data-address$="/additionalQuantity"] textarea')).toHaveCount(0);
    await openTab(page,'goods');const confirmed=page.locator('[data-address="goods/goods-1/tariffConfirmed"] select');await expect(confirmed).toHaveValue('yes');
    await confirmed.selectOption('no');await expect(await calculateButton(page)).toBeDisabled();
    const blocked=await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();return(await fetch('/api/calculate',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({revision:s.dataRevision})})).status;});assert.equal(blocked,422);
    await openTab(page,'goods');await confirmed.selectOption('yes');
    const calculate=await calculateButton(page);await expect(calculate).toBeEnabled();
    await calculate.click();await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
  }finally{await browser.close();await server.stop();}
});

test('calculation shows statutory values without manual rate fields and rejects forged rates',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page,2);
    await toCalculation(page);await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
    await expect(page.locator('#section-statutory')).toContainText('6 МРП = 25 950,00 KZT');await expect(page.locator('.ib .kv').filter({hasText:'НДС 5060'}).first()).toContainText('16 % от');
    await expect(page.locator('[data-address$="/vatRate"], [data-address$="/feeBase"], [data-address$="/feeAdditional"], [data-address$="/dutyRate"], [data-address$="/dutyFormula"]')).toHaveCount(0);
    const forged=await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/api/draft',{method:'PATCH',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({revision:s.dataRevision,changes:[{fieldId:'goods.vatRate',entityId:'goods-1',value:'1'}]})});return{status:response.status,json:await response.json()};});assert.ok(forged.status>=400);assert.equal(forged.json.error.code,'FIELD_READ_ONLY');
    await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
    const result=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).calculation);assert.equal(result.totals.fee,'25950.00');assert.deepEqual(result.graphB,[]);assert.ok(result.ruleHash);
    await expect(page.locator('#section-rate .kv').filter({hasText:'USD'})).toContainText('455,63 KZT на');await expect(page.locator('.calculation-page input, .calculation-page select, .calculation-page textarea')).toHaveCount(0);await expect(page.getByRole('button',{name:'Рассчитать',exact:true})).toHaveCount(0);await expect(page.locator('#section-party')).toHaveCount(0);
  }finally{await browser.close();await server.stop();}
});

test('review calculation and return keep one revision and reject an invalid new price',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page,2);
    const sender=text(page,'#graph-2');await sender.fill('Сохранённый полный отправитель');await sender.blur();await toCalculation(page);
    await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
    const before=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).calculation.hash);
    await openTab(page,'parties');await expect(text(page,'#graph-2')).toHaveValue('Сохранённый полный отправитель');
    await openTab(page,'goods');const price=page.locator('#graph-42 .field-row textarea');await price.fill('100');await price.blur();
    await expect.poll(()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.goods[0].invoiceValue)).toBe('100');
    await toCalculation(page);await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
    const after=await page.evaluate(async()=>(await(await fetch('/api/session')).json()).calculation);assert.notEqual(after.hash,before);assert.equal(after.items[0].nationalInvoiceValue,'45563.00');assert.equal(after.totals.fee,'25950.00');assert.ok(after.ruleHash);
    await openTab(page,'goods');await price.fill('не число');await price.blur();await expect(await calculateButton(page)).toBeDisabled();await openTab(page,'goods');await expect(price).toHaveValue('не число');
    const status=await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();return(await fetch('/api/calculate',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({revision:s.dataRevision})})).status;});assert.equal(status,422);
    await price.fill('123');await price.blur();await expect(await calculateButton(page)).toBeEnabled();
  }finally{await browser.close();await server.stop();}
});

test('failed and delayed saves preserve neighbouring text and unsaved goods input',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});await seed(page,2);
    await openTab(page,'goods');await page.route('**/api/draft',route=>route.fulfill({status:401,json:{error:{code:'SESSION_REQUIRED',message:'Проверка текущей сессии'}}}),{times:1});
    const openDescription=async()=>{const button=page.locator('#graph-31').getByRole('button',{name:'Изменить блок «Описание»'});if(await button.count())await button.click();};
    const description=page.locator('#graph-31 [data-address$="/description"] textarea');await openDescription();
    await description.fill('Несохранённое описание товара');await description.blur();await expect(page.locator('.session-connection')).toBeVisible();
    await openTab(page,'parties');await openTab(page,'goods');await openDescription();await expect(description).toHaveValue('Несохранённое описание товара');
    await openTab(page,'parties');await page.route('**/api/draft',async route=>{await new Promise(resolve=>setTimeout(resolve,250));await route.continue();},{times:1});
    const sender=text(page,'#graph-2'),consignee=text(page,'#graph-8');await sender.fill('Отправитель после очереди');await consignee.focus();await consignee.fill('Соседний несохранённый получатель');
    await expect.poll(()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.graphTexts?.['graph/2/_']?.value)).toBe('Отправитель после очереди');
    await expect(consignee).toHaveValue('Соседний несохранённый получатель');await consignee.blur();
    await expect.poll(()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.graphTexts?.['graph/8/_']?.value)).toBe('Соседний несохранённый получатель');
  }finally{await browser.close();await server.stop();}
});
