import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {authCookie,newContext,newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';

const base='http://127.0.0.1:8080';

test('menu collapses, only documents open before recognition and the preloader blocks the upload',async()=>{
  const browser=await chromium.launch({channel:'msedge',headless:true});
  try {
    const page=await newPage(browser,{viewport:{width:1440,height:900}});await page.goto(base);
    await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();
    await expect(page.getByText('admin',{exact:true})).toBeVisible();await expect(page.getByText('Администратор',{exact:true})).toBeVisible();
    // Five more declaration kinds are in progress: disabled in the menu and on the screen, three tiles of one size per row.
    for(const code of ['ЭК 10','ТТ 80','ИМ 70','ИМ 53','ИМ 78']){
      await expect(page.getByRole('button',{name:`${code} — в работе`,exact:true})).toBeDisabled();
      await expect(page.getByRole('article',{name:new RegExp(`^${code} · `)}).getByRole('button',{name:'Скоро появится'})).toBeDisabled();
    }
    const tiles=await page.locator('.declaration-tile').evaluateAll(nodes=>nodes.map(n=>n.getBoundingClientRect()).map(r=>({top:Math.round(r.top),width:Math.round(r.width),height:Math.round(r.height)})));
    assert.equal(tiles.length,6);assert.equal(new Set(tiles.map(t=>`${t.width}x${t.height}`)).size,1);assert.equal(new Set(tiles.map(t=>t.top)).size,2);
    await expect(page.locator('.declaration-tile.planned .in-progress')).toHaveCount(5);await expect(page.locator('.menu-sub.planned .in-progress')).toHaveCount(5);
    // "Новая ДТ40" on an empty draft opens it without a question.
    await page.getByRole('button',{name:'Новая ДТ40'}).click();await expect(page.getByRole('heading',{level:1})).toHaveText(/^Декларация ДТ40 · черновик/);
    await expect(page.getByRole('dialog')).toHaveCount(0);await page.goBack();await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Свернуть меню'}).click();await expect(page.getByText('Администратор',{exact:true})).toHaveCount(0);
    await page.getByRole('button',{name:'Развернуть меню'}).click();await expect(page.getByText('Администратор',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Открыть',exact:true}).click();
    await expect(page.getByRole('button',{name:'Развернуть меню'})).toBeVisible();
    const draftTitle=/^Декларация ДТ40 · черновик от \d{2}\.\d{2}\.\d{4}$/;
    await expect(page.getByRole('heading',{level:1})).toHaveText(draftTitle);
    // The draft lives at #dt40: a reload keeps it, the site root shows the declarations again, "Back" returns to the draft.
    assert.equal(new URL(page.url()).hash,'#dt40');
    await page.reload();await expect(page.getByRole('heading',{level:1})).toHaveText(draftTitle);
    await page.goto(base);await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();await expect(page.getByText('Администратор',{exact:true})).toBeVisible();
    await page.goBack();await expect(page.getByRole('heading',{level:1})).toHaveText(draftTitle);
    await page.getByRole('button',{name:'Развернуть меню'}).click();await page.getByRole('button',{name:'Декларация',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();assert.equal(new URL(page.url()).hash,'');
    await page.getByRole('button',{name:'Открыть',exact:true}).click();await expect(page.getByRole('heading',{level:1})).toHaveText(draftTitle);
    const tabs=page.getByRole('tablist',{name:'Этапы ДТ40'});
    await expect(tabs.getByRole('tab')).toHaveText(['Документы','Опросник','Участники','Перевозка','Товары','Стоимость и платежи','Расчёт и печать']);
    await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
    for(const name of ['Опросник','Участники','Перевозка','Товары','Стоимость и платежи','Расчёт и печать'])await expect(page.getByRole('tab',{name})).toBeDisabled();
    const widths=await tabs.getByRole('tab').evaluateAll(items=>items.map(item=>Math.round(item.getBoundingClientRect().width)));
    assert.ok(Math.max(...widths)-Math.min(...widths)<=1,`equal tab widths: ${widths}`);
    let release;const held=new Promise(resolve=>{release=resolve;});
    await page.route('**/api/documents',async route=>{await held;await route.continue();});
    await page.locator('input[type=file]').setInputFiles([{name:'invoice.pdf',mimeType:'application/pdf',buffer:Buffer.from('%PDF-1.4\n%%EOF\n')}]);
    const preloader=page.locator('.preloader');await expect(preloader).toBeVisible();
    await expect(preloader).toContainText('Определяем виды документов');await expect(preloader).toContainText('invoice.pdf');
    const time=preloader.locator('.preloader-time');await expect(time).toHaveText(/^\d+ с$/);
    const first=Number((await time.textContent()).replace(/\D/g,''));
    await page.waitForTimeout(1300);const later=Number((await time.textContent()).replace(/\D/g,''));
    assert.ok(later>first,`timer grows: ${first} → ${later}`);
    assert.equal(await page.locator('.app-layout').getAttribute('inert'),'');
    release();await expect(preloader).toHaveCount(0);
  } finally {await browser.close();}
});

test('a tab with an error is orange and keeps the result tab closed',async()=>{
  const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php'],{encoding:'utf8'}));
  const browser=await chromium.launch({channel:'msedge',headless:true});
  try {
    const context=await newContext(browser,{viewport:{width:1440,height:900}});
    await context.addCookies([{name:'customs_session',value:fixture.token,url:base,httpOnly:true,sameSite:'Strict'},authCookie(fixture.authToken)]);
    const page=await context.newPage();await page.goto(base+'/#dt40');
    await expect(page.getByRole('tab',{name:'Участники'})).toBeEnabled();
    await expect(page.getByRole('tab',{name:'Товары'})).toHaveAttribute('data-state','wait');
    await expect(page.getByRole('tab',{name:'Расчёт и печать'})).toBeDisabled();
    await page.getByRole('tab',{name:'Перевозка'}).click();await expect(page.getByRole('tab',{name:'Перевозка'})).toHaveAttribute('aria-selected','true');
    await page.getByRole('tab',{name:'Документы'}).click();await expect(page.getByRole('tab',{name:'Документы'})).toHaveAttribute('aria-selected','true');
    // "Новая ДТ40" over a draft with documents asks first; "Отмена" keeps the draft.
    await page.goto(base);await page.getByRole('button',{name:'Новая ДТ40'}).click();
    const dialog=page.getByRole('dialog');await expect(dialog).toContainText('Начать новую ДТ40?');
    await dialog.getByRole('button',{name:'Отмена'}).click();await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();
  } finally {await browser.close();}
});
