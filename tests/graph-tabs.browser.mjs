import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {answer,openTab} from './support/tabs.mjs';

async function seed(page,count){await page.goto('/');await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();await page.evaluate(async n=>{const s=await(await fetch('/api/session')).json();const response=await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({goodsCount:n})});if(!response.ok)throw Error(await response.text());},count);await page.reload();await page.locator('#graph-2').waitFor();}
const draft=page=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft);

test('graph tabs: blocks per tab, graph 14 follows graph 8, graphs 8/9 refer to 14, goods blocks with confirmed delete, costs and payments tables',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await newPage(browser,{baseURL:server.base,viewport:{width:1440,height:960}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await seed(page,2);
    // Parties: agreed blocks; graph 14 offers "the same as graph 8" or another person; graphs 8 and 9 show the «см. графу 14 ДТ» mark.
    await expect(page.locator('#tab-parties')).toHaveAttribute('aria-selected','true');
    assert.deepEqual(await page.locator('.review-page .graph-block h2').allTextContents(),['Отправитель и получатель','Лица по декларации']);
    await expect(page.getByRole('combobox',{name:'Графа 9: лицо'})).toHaveCount(0);
    const graph14=page.getByRole('combobox',{name:'Графа 14: лицо'});const own=async()=>(await draft(page)).graphTexts?.['graph/14/_']?.value;
    const same8=page.getByRole('checkbox',{name:'Графа 8: совпадает с декларантом (графа 14)'});const same9=page.getByRole('checkbox',{name:'Графа 9: совпадает с декларантом (графа 14)'});
    await expect(graph14).toHaveValue('same');await expect(page.locator('#graph-14 .graph-text-editor')).toHaveCount(0);await expect(page.locator('#graph-14 .graph-mirror-value')).toHaveText(await page.locator('#graph-8 .graph-text-editor textarea').inputValue());
    await expect(same8).toBeChecked();await expect(same8).toBeDisabled();
    const payer=page.locator('#graph-9 .graph-text-editor textarea');await payer.fill('Другой плательщик и адрес');await payer.blur();await expect(same9).not.toBeChecked();
    await payer.fill(await page.locator('#graph-8 .graph-text-editor textarea').inputValue());await payer.blur();await expect(same9).toBeChecked();
    await graph14.selectOption('other');const declarant=page.locator('#graph-14 .graph-text-editor textarea');await declarant.fill('Другой декларант');await declarant.blur();await expect.poll(own).toBe('Другой декларант');await expect(same8).not.toBeChecked();await expect(same9).not.toBeChecked();
    await graph14.selectOption('same');await expect.poll(own).toBe(undefined);await expect(page.locator('#graph-14 .graph-text-editor')).toHaveCount(0);await expect(same8).toBeChecked();
    // Fields are multi-line text areas that grow with the text; Enter finishes a single-line value.
    const sender=page.locator('#graph-2 .graph-text-editor textarea');const before=(await sender.boundingBox()).height;await sender.fill('Строка один\nСтрока два\nСтрока три\nСтрока четыре');assert.ok((await sender.boundingBox()).height>before);await sender.blur();
    // Transport and costs carry their own blocks; a tab never shows graphs of another tab.
    await openTab(page,'transport');assert.deepEqual(await page.locator('.review-page .graph-block h2').allTextContents(),['Страны','Транспорт','Место и грузовые места']);await expect(page.locator('#graph-2')).toHaveCount(0);
    await openTab(page,'costs');assert.deepEqual(await page.locator('.review-page .graph-block h2').allTextContents(),['Сделка','Таможенная стоимость','Уплата']);
    // Costs: an expense is a table row with its own delete button.
    await expect(page.locator('#section-cost')).toContainText('Расходов нет');await page.getByRole('button',{name:'+ Добавить расход',exact:true}).click();
    const costs=page.getByRole('table',{name:'Расходы'});await expect(costs.locator('.entity-table-row:not(.entity-table-head)')).toHaveCount(1);await expect(costs.locator('.entity-cell .field-label').first()).toContainText('Вид корректировки');
    await costs.getByRole('button',{name:'Удалить строку 1'}).click();await expect(page.locator('#section-cost')).toContainText('Расходов нет');
    // Payments: graph B shows the answer of «Есть подтверждение уплаты платежей?»; the link opens the question, «Да» opens the table.
    const paid=page.locator('[data-question="paid"]');
    await page.locator('#section-payment .fact-answer').first().getByRole('button',{name:'Изменить на вкладке «Опросник»'}).click();await expect(paid.locator('select')).toBeFocused();
    await answer(page,'paid','Да');await expect(paid.locator('.value-status')).toHaveText('Введено вручную');
    await openTab(page,'costs');await expect(page.locator('#section-payment .fact-answer').first()).toContainText('Да');
    await page.getByRole('button',{name:'+ Добавить платёж',exact:true}).click();await expect(page.getByRole('table',{name:'Платёжные документы'}).locator('.entity-table-row:not(.entity-table-head)')).toHaveCount(1);
    // «Нет» would exclude the payment rows of graph B: a Modal asks first.
    await openTab(page,'questions');await answer(page,'paid','Нет');
    const change=page.getByRole('dialog',{name:'Изменить ответ?'});await expect(change).toContainText('Графа B');await change.getByRole('button',{name:'Изменить ответ'}).click();
    await expect.poll(async()=>(await draft(page)).payments.length).toBe(0);
    await openTab(page,'costs');await expect(page.getByRole('button',{name:'+ Добавить платёж',exact:true})).toHaveCount(0);
    // Goods: blocks one under another; delete asks for a confirmation.
    await openTab(page,'goods');const blocks=page.locator('article.goods-block');await expect(blocks).toHaveCount(2);await expect(page.locator('#graph-35-goods-2')).toBeVisible();
    await page.getByRole('button',{name:'+ Добавить товар',exact:true}).click();await expect(blocks).toHaveCount(3);
    const removal=page.getByRole('dialog',{name:'Удалить товар 3?'});
    await page.getByRole('button',{name:'Удалить товар 3'}).click();await removal.getByRole('button',{name:'Отмена',exact:true}).click();await expect(blocks).toHaveCount(3);
    await page.getByRole('button',{name:'Удалить товар 3'}).click();await removal.getByRole('button',{name:'Удалить',exact:true}).click();await expect(blocks).toHaveCount(2);
    assert.equal((await draft(page)).goods.length,2);
    // Footer moves between tabs.
    await page.getByRole('button',{name:'Далее: Стоимость и платежи →',exact:true}).click();await expect(page.locator('#tab-costs')).toHaveAttribute('aria-selected','true');
    await page.getByRole('button',{name:'← Товары',exact:true}).click();await expect(page.locator('#tab-goods')).toHaveAttribute('aria-selected','true');
    assert.deepEqual(errors,[]);
  }finally{await browser.close();await server.stop();}
});
