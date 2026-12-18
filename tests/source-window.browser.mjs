import {test} from 'node:test';
import {execFileSync} from 'node:child_process';
import {authCookie,newContext,newPage} from './support/auth.mjs';
import {chromium,expect} from '@playwright/test';
import {openTab} from './support/tabs.mjs';

test('an empty field with a rejected AI candidate is not marked "В поле" and "Подставить" saves it as a manual value',async()=>{
 const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php','rejected'],{encoding:'utf8'}));
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try{
  const context=await newContext(browser,{viewport:{width:1440,height:960}});
  await context.addCookies([{name:'customs_session',value:fixture.token,url:'http://127.0.0.1:8080',httpOnly:true,sameSite:'Strict'},authCookie(fixture.authToken)]);
  const page=await context.newPage();await page.goto('http://127.0.0.1:8080/#dt40');await page.locator('#graph-2').waitFor();await openTab(page,'transport');
  const row=page.locator('[data-address="declaration/_/dispatchCountry"]');await row.scrollIntoViewIfNeeded();
  await row.getByRole('button',{name:'Источники значения'}).click();
  const panel=page.getByRole('dialog',{name:'Источники значения'});
  // Lines and quotes of the document are not shown (design system, SourceButton): the row holds the value itself.
  const line=panel.getByRole('row').filter({hasText:'Инвойс'});
  await expect(line).toContainText('CN');await expect(line).toContainText('не подтверждено');await expect(line).not.toContainText('Country of dispatch');
  await expect(panel.getByText('В поле',{exact:true})).toHaveCount(0);
  // The document name opens the file itself.
  const file=line.getByRole('link',{name:/Инвойс/});await expect(file).toHaveAttribute('href',/^\/api\/documents\/[0-9a-f]{32}\/file$/);await expect(file).toHaveAttribute('target','_blank');
  // The route itself (file, missing document, removed file) is covered by tests/php/DocumentFileRouteTest.php.
  await line.getByRole('button',{name:'Подставить'}).click();
  await expect(row.locator('.value-status')).toHaveText('Введено вручную',{timeout:20000});
  await expect.poll(()=>page.evaluate(async()=>(await(await fetch('/api/session')).json()).draft.declaration.dispatchCountry)).toBe('CN');
 } finally {await browser.close();}
});
