import {test} from 'node:test';
import {chromium,expect} from '@playwright/test';
import {graphServer} from './support/graph-server.mjs';

test('first page lists the most recently touched document kind first and newest files on top',async()=>{
  const server=await graphServer();const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try {
    const page=await browser.newPage({viewport:{width:1366,height:900}});await page.goto(server.base);
    const search=page.getByRole('combobox',{name:'Вид документа',exact:true});
    const kinds=()=>page.locator('.upload-group .upload-group-heading strong').evaluateAll(nodes=>nodes.map(node=>node.textContent.slice(0,5)));
    const add=async code=>{await search.fill(code);await page.getByRole('option').filter({hasText:code}).first().click();};
    const attach=async(code,file)=>{
      const group=page.locator('.upload-group').filter({hasText:code});const files=await group.locator('.file-row').count();
      const chooser=page.waitForEvent('filechooser');await group.getByRole('button',{name:'Прикрепить файлы',exact:true}).click();await(await chooser).setFiles(file);
      await expect(page.locator('.upload-group').filter({hasText:code}).locator('.file-row')).toHaveCount(files+1);
    };

    for(const code of ['02016','03011','11004']){await add(code);await expect(page.locator('.upload-group').filter({hasText:code})).toHaveCount(1);}
    await expect.poll(kinds).toEqual(['11004','03011','02016']);

    await add('02016');
    await expect.poll(kinds).toEqual(['02016','11004','03011']);
    await expect(page.locator('.upload-group')).toHaveCount(3);

    await attach('03011','reference/source-documents/example3-sd20260995/04023-SWIFT.pdf');
    await expect.poll(kinds).toEqual(['03011','02016','11004']);

    await attach('03011','reference/source-documents/example2/авиа.pdf');
    await expect(page.locator('.upload-group').filter({hasText:'03011'}).locator('.file-name')).toHaveText(['авиа.pdf','04023-SWIFT.pdf']);

    await page.reload();
    await expect.poll(kinds).toEqual(['03011','02016','11004']);
    await expect(page.locator('.upload-group').filter({hasText:'03011'}).locator('.file-name')).toHaveText(['авиа.pdf','04023-SWIFT.pdf']);
  } finally {await browser.close();await server.stop();}
});
