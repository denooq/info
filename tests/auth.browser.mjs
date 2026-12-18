import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {chromium,expect} from '@playwright/test';

// The local server runs with the example administrator admin / admin (accepted from 127.0.0.1 only), see docs/auth.md.
const base='http://127.0.0.1:8080';

test('login page, administrator form, wrong password, login, user block and logout',async()=>{
  execFileSync('.local-tools/php/php.exe',['tests/support/reset-login-throttle.php']);
  const browser=await chromium.launch({channel:'msedge',headless:true});
  try {
    const page=await browser.newPage({viewport:{width:1440,height:900}});
    await page.goto(base);
    await expect(page.getByRole('heading',{name:'Вход в систему'})).toBeVisible();
    await expect(page.getByRole('button',{name:'Войти с помощью ЭЦП'})).toBeVisible();
    await expect(page.getByText('Нужна ЭЦП юридического лица')).toBeVisible();
    // Nothing of the app is reachable without a login.
    assert.equal((await page.request.get(base+'/api/registry')).status(),401);
    assert.equal((await page.request.post(base+'/api/session')).status(),401);

    await page.getByRole('button',{name:'Для администратора'}).click();
    const login=page.getByLabel('Логин');const password=page.getByLabel('Пароль',{exact:true});
    await expect(login).toBeVisible();await expect(page.getByRole('button',{name:'Войти с помощью ЭЦП'})).toBeVisible();
    await login.fill('admin');await password.fill('wrong-password');
    await page.getByRole('button',{name:'Показать пароль'}).click();await expect(password).toHaveAttribute('type','text');
    await page.getByRole('button',{name:'Скрыть пароль'}).click();await expect(password).toHaveAttribute('type','password');
    await page.getByRole('button',{name:'Войти',exact:true}).click();
    await expect(page.getByRole('alert')).toContainText('Неверный логин или пароль');

    await password.fill('admin');await page.getByRole('button',{name:'Войти',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();
    const menu=page.getByRole('complementary',{name:'Меню'});
    await expect(menu.getByText('admin',{exact:true})).toBeVisible();await expect(menu.getByText('Администратор',{exact:true})).toBeVisible();
    await expect(menu.getByText('Личный кабинет')).toHaveCount(0);
    await page.getByRole('button',{name:'Открыть',exact:true}).click();
    await expect(page.getByRole('heading',{level:1})).toHaveText(/^Декларация ДТ40 · черновик от/);

    // A reload keeps the login; "Выйти" ends it and the API is closed again.
    await page.reload();await expect(page.getByRole('heading',{level:1})).toHaveText(/^Декларация ДТ40 · черновик от/);
    await page.getByRole('button',{name:'Развернуть меню'}).click();
    await page.getByRole('button',{name:'Выйти'}).click();
    await expect(page.getByRole('heading',{name:'Вход в систему'})).toBeVisible();
    assert.equal((await page.request.get(base+'/api/session')).status(),401);
  } finally {await browser.close();}
});
