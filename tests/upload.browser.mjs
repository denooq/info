import {test} from 'node:test';
import assert from 'node:assert/strict';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';
import {readFile} from 'node:fs/promises';
import {join} from 'node:path';

test('one upload field takes several files or a dropped bundle without a document kind',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await browser.newPage({viewport:{width:1366,height:900}});await page.goto(server.base);
    await page.getByRole('button',{name:'Открыть',exact:true}).click();
    await expect(page.getByRole('tablist',{name:'Этапы ДТ40'}).getByRole('tab')).toHaveText(['Документы','Участники','Перевозка','Товары','Стоимость и платежи','Расчёт и печать']);
    assert.equal(await page.getByRole('combobox',{name:'Вид документа',exact:true}).count(),0,'the first step has no kind selector');
    const pendingChooser=page.waitForEvent('filechooser');await page.getByRole('button',{name:'Выбрать файлы',exact:true}).click();
    const chooser=await pendingChooser;assert.equal(chooser.isMultiple(),true);
    const pendingUpload=page.waitForRequest(r=>r.url().endsWith('/api/documents')&&r.method()==='POST');
    await chooser.setFiles(['reference/source-documents/example2/авиа.pdf','reference/source-documents/смр.pdf']);
    assert.match((await pendingUpload).headers()['content-type'],/^multipart\/form-data; boundary=/);
    await expect(page.locator('.file-row')).toHaveCount(2);
    const last=JSON.parse(await readFile(join(server.root,'last-upload.json'),'utf8'));assert.deepEqual([last.kind,last.name,last.uploaded],[null,'смр.pdf',true]);
    // A dropped bundle goes through the same field.
    const bundle=await readFile('reference/source-documents/example2/авиа.pdf');
    const transfer=await page.evaluateHandle(bytes=>{const data=new DataTransfer();data.items.add(new File([new Uint8Array(bytes)],'комплект.pdf',{type:'application/pdf'}));return data;},[...bundle]);
    await page.locator('.drop-zone').dispatchEvent('drop',{dataTransfer:transfer});
    await expect(page.locator('.file-row')).toHaveCount(3);await expect(page.locator('.file-row').nth(2)).toContainText('комплект.pdf');
    const broken=page.waitForEvent('filechooser');await page.getByRole('button',{name:'Выбрать файлы',exact:true}).click();
    await(await broken).setFiles({name:'broken.pdf',mimeType:'application/pdf',buffer:Buffer.from('not a PDF')});
    await expect(page.locator('.upload-file-error')).toContainText('broken.pdf');await expect(page.locator('.file-row')).toHaveCount(3);
    await page.getByRole('button',{name:'Удалить смр.pdf',exact:true}).click();await expect(page.locator('.file-row')).toHaveCount(2);
    await page.reload();await expect(page.locator('.file-row')).toHaveCount(2);
    const state=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));
    assert.equal(state.jobs.length,0);assert.equal(state.phase,'uploading');assert.ok(state.documents.every(d=>d.documentKind===null));
    await expect(page.getByRole('button',{name:'Распознать документы',exact:true})).toBeEnabled();
  } finally {await browser.close();await server.stop();}
});

test('documents step lists graph 44, edits number and date, deletes a document and attaches a file with a chosen kind',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await browser.newPage({viewport:{width:1366,height:900}});await page.goto(server.base);await page.getByRole('button',{name:'Открыть',exact:true}).click();await page.getByRole('heading',{name:'Подготовьте декларацию ИМ 40',exact:true}).waitFor();
    await page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();await fetch('/fixture/seed',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrfToken},body:JSON.stringify({emptyDocuments:true,recordType:'04031',documentsStep:true})});});await page.reload();
    await page.getByRole('heading',{name:'Документы (графа 44)',exact:true}).waitFor();
    await expect(page.getByRole('tab',{selected:true})).toHaveText('Документы');
    const row=page.locator('.documents-table [data-document-kind="04031"]');await expect(row).toHaveCount(1);
    await expect(row).toContainText('Загружен');await expect(row.locator('.document-record-kind')).toHaveAttribute('title','invoice-fixture.pdf');
    const number=row.locator('[data-address$="/number"] input');const date=row.locator('[data-address$="/date"] input');
    await page.route('**/api/entities',async route=>{await new Promise(r=>setTimeout(r,200));await route.continue();},{times:1});
    await number.fill('FREIGHT-1');await number.blur();await date.fill('2026-10-28');await date.blur();
    await expect.poll(async()=>page.evaluate(async()=>{const s=await(await fetch('/api/session')).json();const d=s.draft.documents.find(d=>d.kind==='04031');return [d?.number,d?.date,s.phase,s.intake.pending];})).toEqual(['FREIGHT-1','2026-10-28','documents',false]);
    // Attaching: the kind comes from the classifier, the file is required.
    const search=page.getByRole('combobox',{name:'Добавить документ',exact:true});await search.fill('04021');await page.getByRole('option').filter({hasText:'04021'}).click();
    const chooser=page.waitForEvent('filechooser');await page.getByRole('button',{name:'Приложить файл',exact:true}).click();
    await(await chooser).setFiles('reference/source-documents/example2/авиа.pdf');
    await expect(page.locator('.documents-table [data-document-kind="04021"]')).toHaveCount(1);await expect(page.locator('.documents-table [data-document-kind="04021"]')).toContainText('Будет обработан');
    assert.equal(JSON.parse(await readFile(join(server.root,'last-upload.json'),'utf8')).kind,'04021');
    await expect(page.getByText('Список документов изменён. «Далее» обработает комплект заново.',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Удалить документ 04031 (invoice-fixture.pdf)',exact:true}).click();await expect(row).toHaveCount(0);
    const state=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));
    assert.deepEqual(state.documents.map(d=>d.name),['авиа.pdf']);assert.equal(state.draft.documents.some(d=>d.kind==='04031'),false);
    const next=page.waitForRequest(r=>r.url().endsWith('/api/intake/next')&&r.method()==='POST');await page.getByRole('button',{name:'Далее',exact:true}).click();await next;
    await expect(page.locator('.preloader')).toContainText('Распознаём документы и заполняем графы');await expect(page.locator('#documents-heading')).toHaveText('Документы (графа 44)');
    const after=await page.evaluate(async()=>(await(await fetch('/api/session')).json()));assert.equal(after.phase,'recognizing');assert.ok(after.jobs.some(j=>j.kind==='ocr'));
  } finally {await browser.close();await server.stop();}
});
