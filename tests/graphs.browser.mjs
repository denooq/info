import {test} from 'node:test';
import assert from 'node:assert/strict';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';

test('candidate buttons appear only for alternatives and an authentication failure retains edited inputs',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await browser.newPage({viewport:{width:1440,height:960}});await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('heading',{name:'Подготовьте декларацию ИМ 40',exact:true}).waitFor();
    async function fixture(count){await page.evaluate(async n=>{let s=await(await fetch('/api/session')).json();if(s.phase==='uploading')s=await(await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:'{}'})).json();await fetch('/fixture/candidates',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({count:n})});},count);await page.reload();await page.locator('#graph-35').waitFor();}
    await fixture(1);await expect(page.locator('#graph-35 .candidate')).toHaveCount(0);await expect(page.locator('#graph-35 input')).toHaveValue('27860');
    await fixture(2);await expect(page.locator('#graph-35 .candidate')).toHaveCount(2);const choice=page.getByRole('button',{name:'27860 кг',exact:true});await choice.hover();await expect(page.locator('.floating-source').filter({hasText:'Транспортная накладная'})).toBeVisible();await choice.click();await expect(page.locator('#graph-35 input')).toHaveValue('27860');
    const description=page.locator('[data-address="graph/31/goods-1"] textarea');await page.route('**/api/draft',route=>route.fulfill({status:401,json:{error:{code:'SESSION_REQUIRED',message:'Проверка cookie'}}}),{times:1});
    await description.fill('Несохранённый ввод при ошибке сессии');await description.blur();await expect(page.locator('.session-connection')).toBeVisible();await expect(description).toHaveValue('Несохранённый ввод при ошибке сессии');await expect(page.locator('#graph-35 input')).toHaveValue('27860');
  }finally{await browser.close();await server.stop();}
});

test('54 compact graph cards retain 57 positions, strict review gate, five goods and a third calculation page',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await browser.newPage({viewport:{width:1440,height:960}});const runtimeErrors=[];page.on('pageerror',e=>runtimeErrors.push(e.message));await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('heading',{name:'Подготовьте декларацию ИМ 40',exact:true}).waitFor();
    const seeded=await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();return(await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({goodsCount:5})})).json();});assert.equal(seeded.reviewValidation.valid,true,JSON.stringify(seeded.reviewValidation));
    await page.reload();await page.getByRole('heading',{name:'Проверьте данные декларации',exact:true}).waitFor();
    await expect(page.locator('.graphs-grid > .graph-card:not(.graph-child-card)')).toHaveCount(54);await expect(page.locator('.graphs-grid > .graph-child-card')).toHaveCount(2);await expect(page.locator('[data-graph-id]')).toHaveCount(57);assert.equal(await page.locator('nav span').count(),3);
    const columns=await page.locator('.graphs-grid').evaluate(el=>getComputedStyle(el).gridTemplateColumns.split(' ').length);assert.equal(columns,1);
    await page.getByRole('combobox',{name:'Товар для граф 31–47'}).selectOption('goods-2');const mass=page.locator('[data-address="goods/goods-2/grossMass"] input');await mass.fill('28100');await mass.blur();await expect(mass).toHaveValue('28100');
    await page.getByRole('combobox',{name:'Товар для граф 31–47'}).selectOption('goods-1');await expect(page.locator('[data-address="goods/goods-1/grossMass"] input')).toHaveValue('27860');
    const consignee=page.locator('[data-address="graph/8/_"] textarea');await consignee.fill('');await consignee.blur();await expect(page.getByRole('button',{name:'К расчёту',exact:true})).toBeDisabled();
    let blocked=await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();const r=await fetch('/api/calculate',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({revision:s.dataRevision})});return{status:r.status,json:await r.json()};});assert.equal(blocked.status,422);assert.equal(blocked.json.error.code,'DECLARATION_INVALID');
    await consignee.fill('Проверочный получатель');await consignee.blur();await expect(page.getByRole('button',{name:'К расчёту',exact:true})).toBeEnabled();await page.getByRole('button',{name:'К расчёту',exact:true}).click();await page.getByRole('heading',{name:'Расчёт декларации',exact:true}).waitFor();
    await expect(page.getByRole('button',{name:'Создать',exact:true})).toHaveCount(0);await page.getByRole('button',{name:'Рассчитать',exact:true}).click();await page.getByRole('heading',{name:'Итоги',exact:true}).waitFor();
    const calculatedValue=page.getByRole('textbox',{name:'Таможенная стоимость, KZT',exact:true}).first();const formulaValue=await calculatedValue.inputValue();await calculatedValue.fill('1');await calculatedValue.blur();await expect(page.getByText('Ручные итоги расходятся с формулой.',{exact:false})).toBeVisible();await page.getByRole('button',{name:'Пересчитать',exact:true}).click();await expect(calculatedValue).toHaveValue(formulaValue);
    await page.getByRole('button',{name:'К проверке данных',exact:true}).click();await expect(page.locator('#graph-12')).not.toContainText('Будет рассчитано');
    await expect(page.locator('#graph-47 .graph-payments tbody tr')).toHaveCount(3);
    await page.setViewportSize({width:390,height:844});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    assert.deepEqual(runtimeErrors,[]);
  }finally{await browser.close();await server.stop();}
});
