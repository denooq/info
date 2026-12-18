import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {closeNotifications} from './support/tabs.mjs';

test('a document added from the classifier waits for its file and "Распознать" opens the other tabs',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{viewport:{width:1366,height:900}});await page.goto(server.base);
    await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({emptyDocuments:true,recordType:'04031',documentsStep:true})});});
    await page.reload();await page.locator('.documents-table').waitFor();
    await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
    await expect(page.getByRole('tab',{name:'Участники'})).toBeDisabled();
    await expect(page.locator('.document-record-head')).toHaveText(['Вид документаНомерДатаУдалить']);
    await expect(page.getByText('графа 44')).toHaveCount(0);
    const recognize=page.getByRole('button',{name:'Распознать',exact:true});await expect(recognize).toBeEnabled();
    const search=page.getByRole('combobox',{name:'Добавить документ из справочника',exact:true});await search.fill('04021');await page.getByRole('option').filter({hasText:'04021'}).click();
    await page.getByRole('button',{name:'+ Добавить',exact:true}).click();
    const draft=page.locator('.documents-table [data-pending="true"]');
    await expect(page.locator('.documents-table .document-record').first()).toHaveAttribute('data-pending','true');
    await expect(draft.getByRole('button',{name:'Прикрепите документ',exact:true})).toBeVisible();
    await expect(draft).toContainText('Прикрепите документ или удалите строку');
    assert.equal(await draft.evaluate(row=>getComputedStyle(row).backgroundColor),'rgb(255, 241, 224)');
    await expect(recognize).toBeDisabled();
    await draft.getByRole('button',{name:'Удалить строку 04021',exact:true}).click();await expect(draft).toHaveCount(0);await expect(recognize).toBeEnabled();
    await recognize.click();await page.getByRole('heading',{name:'Проверьте данные декларации',exact:true}).waitFor();
    await expect(page.getByRole('tab',{name:'Участники'})).toHaveAttribute('aria-selected','true');
    for(const name of ['Участники','Перевозка','Товары','Стоимость и платежи'])await expect(page.getByRole('tab',{name})).toBeEnabled();
  } finally {await browser.close();await server.stop();}
});

test('an unrecognized file is reported at the bottom and leaving the documents needs a confirmation',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{viewport:{width:1366,height:900}});await page.goto(server.base);
    await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({emptyDocuments:true,recordType:'04031',documentsStep:true,failedFile:true})});});
    await page.reload();await page.locator('.documents-table').waitFor();
    const notice=page.locator('.unrecognized-files');
    await expect(notice).toContainText('Не все документы распознаны');await expect(notice).toContainText('scan-unreadable.pdf');
    await expect(page.locator('.documents-table')).not.toContainText('Источник');
    await expect(page.locator('.documents-table')).not.toContainText('не найдено в документе');
    const modal=page.getByRole('dialog',{name:'Не все документы распознаны'});
    await page.getByRole('button',{name:'Распознать',exact:true}).click();
    await expect(modal).toContainText('Данные из нераспознанных файлов не попадут в графы');await modal.getByRole('button',{name:'Отмена',exact:true}).click();await expect(modal).toHaveCount(0);
    await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
    await page.getByRole('button',{name:'Распознать',exact:true}).click();await modal.getByRole('button',{name:'Продолжить',exact:true}).click();
    await page.getByRole('heading',{name:'Проверьте данные декларации',exact:true}).waitFor();
    await page.getByRole('tab',{name:'Документы'}).click();await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
    await closeNotifications(page);
    await page.getByRole('tab',{name:'Участники'}).click();
    await expect(modal).toBeVisible();await page.keyboard.press('Escape');await expect(modal).toHaveCount(0);await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
  } finally {await browser.close();await server.stop();}
});

test('"Сбросить сессию" in the menu asks first and then starts an empty declaration',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{viewport:{width:1366,height:900}});await page.goto(server.base);
    await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({emptyDocuments:true,recordType:'04031',documentsStep:true})});});
    await page.reload();await page.locator('.documents-table').waitFor();
    const sessionId=()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).csrfToken);const before=await sessionId();
    await page.getByRole('button',{name:'Развернуть меню'}).click();
    const reset=page.getByRole('button',{name:'Сбросить сессию',exact:true});const modal=page.getByRole('dialog',{name:'Сбросить сессию?'});
    await reset.click();await expect(modal).toContainText('Загруженные документы и все введённые данные будут удалены');await modal.getByRole('button',{name:'Отмена',exact:true}).click();
    await expect(page.locator('.documents-table')).toBeVisible();assert.equal(await sessionId(),before);
    await reset.click();await modal.getByRole('button',{name:'Сбросить',exact:true}).click();
    await expect(page.locator('.documents-table')).toHaveCount(0);
    await expect(page.getByText('Документов пока нет',{exact:false})).toBeVisible();
    await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
    assert.notEqual(await sessionId(),before);
  } finally {await browser.close();await server.stop();}
});
