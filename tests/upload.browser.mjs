import {test} from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {readFile} from 'node:fs/promises';
import {join} from 'node:path';

test('one upload field takes several files or a dropped bundle and splits them right away',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{viewport:{width:1366,height:900}});let starts=0;page.on('request',r=>{if(r.url().endsWith('/api/recognize'))starts++;});
    await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();
    await expect(page.getByRole('tablist',{name:'Этапы ДТ40'}).getByRole('tab')).toHaveText(['Документы','Опросник','Участники','Перевозка','Товары','Стоимость и платежи','Расчёт и печать']);
    await expect(page.getByText('Документов пока нет. Загрузите файлы или добавьте документ из справочника.',{exact:true})).toBeVisible();
    // A broken file is reported and does not start recognition.
    const broken=page.waitForEvent('filechooser');await page.getByRole('button',{name:'Выбрать документы',exact:true}).click();
    await(await broken).setFiles({name:'broken.pdf',mimeType:'application/pdf',buffer:Buffer.from('not a PDF')});
    await expect(page.locator('.upload-file-error')).toContainText('broken.pdf');assert.equal(starts,0);
    // A dropped bundle goes through the same field and is split into documents at once.
    const bundle=await readFile('reference/source-documents/example2/авиа.pdf');
    const transfer=await page.evaluateHandle(bytes=>{const data=new DataTransfer();data.items.add(new File([new Uint8Array(bytes)],'комплект.pdf',{type:'application/pdf'}));return data;},[...bundle]);
    await page.locator('.drop-zone').dispatchEvent('drop',{dataTransfer:transfer});
    await expect(page.locator('.preloader')).toContainText('Определяем виды документов');await expect.poll(()=>starts).toBe(1);
    const last=JSON.parse(await readFile(join(server.root,'last-upload.json'),'utf8'));assert.deepEqual([last.kind,last.name,last.uploaded],[null,'комплект.pdf',true]);
    const state=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));
    assert.equal(state.phase,'recognizing');assert.deepEqual(state.documents.map(d=>d.name),['комплект.pdf']);assert.ok(state.documents.every(d=>d.documentKind===null));
  } finally {await browser.close();await server.stop();}
});

test('several chosen files are uploaded as one set and recognized once',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{viewport:{width:1366,height:900}});let starts=0;page.on('request',r=>{if(r.url().endsWith('/api/recognize'))starts++;});
    await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();
    const pendingChooser=page.waitForEvent('filechooser');await page.getByRole('button',{name:'Выбрать документы',exact:true}).click();
    const chooser=await pendingChooser;assert.equal(chooser.isMultiple(),true);
    const pendingUpload=page.waitForRequest(r=>r.url().endsWith('/api/documents')&&r.method()==='POST');
    await chooser.setFiles(['reference/source-documents/example2/авиа.pdf','reference/source-documents/смр.pdf']);
    assert.match((await pendingUpload).headers()['content-type'],/^multipart\/form-data; boundary=/);
    await expect(page.locator('.preloader')).toContainText('Определяем виды документов');await expect.poll(()=>starts).toBe(1);
    const state=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));
    assert.deepEqual(state.documents.map(d=>d.name),['авиа.pdf','смр.pdf']);
  } finally {await browser.close();await server.stop();}
});

test('documents tab lists documents, edits number and date, deletes a document and adds one with its file',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await newPage(browser,{viewport:{width:1366,height:900}});await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('button',{name:'Выбрать документы',exact:true}).waitFor();
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({emptyDocuments:true,recordType:'04031',documentsStep:true})});});await page.reload();
    await page.locator('.documents-table').waitFor();
    await expect(page.getByRole('tab',{selected:true})).toHaveText('Документы');
    const row=page.locator('.documents-table [data-document-kind="04031"]');await expect(row).toHaveCount(1);
    await expect(row).toContainText('04031');await expect(row.locator('.document-record-kind')).toHaveAttribute('title','invoice-fixture.pdf');
    const number=row.locator('[data-address$="/number"] input');const date=row.locator('[data-address$="/date"] input');
    await page.route('**/api/entities',async route=>{await new Promise(r=>setTimeout(r,200));await route.continue();},{times:1});
    await number.fill('FREIGHT-1');await number.blur();await date.fill('2026-10-28');await date.blur();
    await expect.poll(async()=>page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();const d=s.draft.documents.find(d=>d.kind==='04031');return [d?.number,d?.date,s.phase,s.intake.pending];})).toEqual(['FREIGHT-1','2026-10-28','documents',false]);
    // Adding: the kind comes from the classifier, the row waits for its file and blocks "Распознать".
    const search=page.getByRole('combobox',{name:'Добавить документ из справочника',exact:true});await search.fill('04021');await page.getByRole('option').filter({hasText:'04021'}).click();
    await page.getByRole('button',{name:'+ Добавить',exact:true}).click();
    const draft=page.locator('.documents-table [data-pending="true"]');await expect(draft).toHaveCount(1);
    await expect(page.locator('.documents-table .document-record').first()).toHaveAttribute('data-pending','true');
    await expect(draft).toContainText('Прикрепите документ или удалите строку');await expect(page.getByRole('button',{name:'Распознать',exact:true})).toBeDisabled();
    const chooser=page.waitForEvent('filechooser');await draft.getByRole('button',{name:'Прикрепите документ',exact:true}).click();
    await(await chooser).setFiles('reference/source-documents/example2/авиа.pdf');
    await expect(draft).toHaveCount(0);await expect(page.locator('.documents-table [data-document-kind="04021"]')).toHaveCount(1);
    await expect(page.locator('.documents-table [data-document-kind="04021"]')).toContainText('Номер и дата появятся после распознавания');
    assert.equal(JSON.parse(await readFile(join(server.root,'last-upload.json'),'utf8')).kind,'04021');
    await expect(page.getByText('Список документов изменён. «Распознать» обработает комплект заново, ваши правки в графах сохранятся.',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Удалить документ 04031 (invoice-fixture.pdf)',exact:true}).click();await expect(row).toHaveCount(0);
    const state=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));
    assert.deepEqual(state.documents.map(d=>d.name),['авиа.pdf']);assert.equal(state.draft.documents.some(d=>d.kind==='04031'),false);
    const next=page.waitForRequest(r=>r.url().endsWith('/api/intake/next')&&r.method()==='POST');await page.getByRole('button',{name:'Распознать',exact:true}).click();await next;
    await expect(page.locator('.preloader')).toContainText('Распознаём документы и заполняем графы');
    const after=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));assert.equal(after.phase,'recognizing');assert.ok(after.jobs.some(j=>j.kind==='ocr'));
  } finally {await browser.close();await server.stop();}
});
