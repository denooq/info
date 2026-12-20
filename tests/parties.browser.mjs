import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {openTab} from './support/tabs.mjs';

async function seed(page,body){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async body=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify(body)});if(!response.ok)throw Error(await response.text());},body);await page.reload();}

test('«Участники»: graphs 2, 8, 9, 14 are one text field with the source arrow and origin; a source conflict is a yellow graph without a notification',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await seed(page,{goodsCount:1,partyConflict:true});
    await openTab(page,'parties');
    // UI-01 (DT-02 §8): Textarea, SourceButton, origin caption; graph 2 and 8 carry the DTS badge.
    for(const id of ['2','8','9']){
      const graph=page.locator(`#graph-${id}`);
      await expect(graph.locator('textarea')).toBeVisible();
      await expect(graph.locator('.compact-meta span').first()).toHaveText(/Из документов|Выбран источник|Введено вручную|По умолчанию|Не заполнено/);
    }
    // The arrow opens «Значение в документах» with each document's value and «Изменить».
    await page.locator('#graph-2').getByRole('button',{name:'Источники значения'}).click();
    const panel=page.getByRole('dialog',{name:'Источники значения'});
    await expect(panel).toContainText('Значение в документах');await expect(panel).toContainText('cmr.pdf');await expect(panel).toContainText('contract.pdf');
    await panel.getByRole('button',{name:'Закрыть'}).click();
    await expect(page.locator('#graph-2 .graph-note')).toHaveText('он же продавец для ДТС');
    await expect(page.locator('#graph-8 .graph-note')).toHaveText('он же покупатель для ДТС');
    await expect(page.locator('#graph-9 .graph-note')).toHaveCount(0);
    // Graph 14 in the MVP variant: «Совпадает с получателем (графа 8)» or another person in the same text field.
    await expect(page.locator('#graph-14').getByRole('combobox',{name:'Графа 14: лицо'})).toBeVisible();
    // VAL-02-02: different tax numbers in two documents → the graph is yellow, the check is not a notification.
    await expect(page.locator('#graph-2')).toHaveClass(/has-conflict/);
    await expect(page.locator('#graph-2 .compact-error')).toContainText('Сверьте источники для «Отправитель / Экспортёр»');
    await expect(page.locator('#notifications',{hasText:'Сверьте источники'})).toHaveCount(0);
    await expect(page.locator('#graph-8')).not.toHaveClass(/has-conflict/);
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
