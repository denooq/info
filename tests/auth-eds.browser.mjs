import {test} from 'node:test';
import assert from 'node:assert/strict';
import {chromium,expect} from '@playwright/test';

// The EDS login of the page with NCALayer replaced by a WebSocket stub. The server side of the check is covered by
// tests/php/EdsLoginTest.php and the Docker test tests/eds/run.sh; here the challenge and login answers are stubbed too.
const base='http://127.0.0.1:8080';
const CHALLENGE={challengeId:'c'.repeat(32),data:'Q2hhbGxlbmdlIGRhdGE=',expiresAt:Math.floor(Date.now()/1000)+120};

/** NCALayer stub: answers the version, refuses the KAZTOKEN probe and signs (or cancels) the "basics" request. */
async function ncalayer(page,{connect=true,answer}){
  const requests=[];
  await page.routeWebSocket(/127\.0\.0\.1:13579/,ws=>{
    if(!connect){ws.close();return;}
    ws.send(JSON.stringify({result:{version:'1.4'}}));
    ws.onMessage(message=>{
      const request=JSON.parse(String(message));requests.push(request);
      if(request.module!=='kz.gov.pki.knca.basics'){ws.send(JSON.stringify({code:'500',message:'module not found'}));return;}
      ws.send(JSON.stringify(answer(request)));
    });
  });
  return requests;
}

async function loginPage(browser){
  const page=await browser.newPage({viewport:{width:1280,height:900}});
  await page.route('**/api/auth/eds/challenge',route=>route.fulfill({json:CHALLENGE}));
  return page;
}

test('EDS login: NCALayer is not running, signing is cancelled, access is refused, success shows the organization',async()=>{
  const browser=await chromium.launch({channel:'msedge',headless:true});
  try {
    let page=await loginPage(browser);await ncalayer(page,{connect:false});
    await page.goto(base);await page.getByRole('button',{name:'Войти с помощью ЭЦП'}).click();
    await expect(page.getByRole('alert')).toContainText('Не удалось подключиться к NCALayer. Запустите NCALayer и повторите вход');
    await page.close();

    page=await loginPage(browser);await ncalayer(page,{answer:()=>({status:true,body:{}})});
    await page.goto(base);await page.getByRole('button',{name:'Войти с помощью ЭЦП'}).click();
    await expect(page.getByRole('alert')).toContainText('Подписание отменено');
    await page.close();

    page=await loginPage(browser);await ncalayer(page,{answer:()=>({status:true,body:{result:['TUlJ']}})});
    await page.route('**/api/auth/eds/login',route=>route.fulfill({status:403,json:{error:{code:'EDS_NOT_ALLOWED',message:'У вас нет доступа к системе. Обратитесь к администратору'}}}));
    await page.goto(base);await page.getByRole('button',{name:'Войти с помощью ЭЦП'}).click();
    await expect(page.getByRole('alert')).toContainText('У вас нет доступа к системе. Обратитесь к администратору');
    await expect(page.getByRole('heading',{name:'Вход в систему'})).toBeVisible();
    await page.close();

    page=await loginPage(browser);
    const signed=await ncalayer(page,{answer:()=>({status:true,body:{result:['TUlJRVhBTVBMRQ==']}})});
    let sent;
    // The stubbed server opens a real administrator login (so the app can load) and reports it as an EDS login.
    await page.route('**/api/auth/eds/login',async route=>{
      sent=route.request().postDataJSON();
      const response=await route.fetch({url:base+'/api/auth/login',postData:JSON.stringify({login:'admin',password:'admin'})});
      const state=await response.json();
      await route.fulfill({response,json:{...state,method:'eds',role:'user',fullName:'ТЕСТОВ ТЕСТ ТЕСТОВИЧ',organization:'АО «ТЕСТ»',iin:'123456789012',bin:'123456789021'}});
    });
    await page.goto(base);await page.getByRole('button',{name:'Войти с помощью ЭЦП'}).click();
    await expect(page.getByRole('heading',{name:'Декларация',exact:true})).toBeVisible();
    const menu=page.getByRole('complementary',{name:'Меню'});
    await expect(menu.getByText('ТЕСТОВ ТЕСТ ТЕСТОВИЧ',{exact:true})).toBeVisible();await expect(menu.getByText('АО «ТЕСТ»',{exact:true})).toBeVisible();
    // NCALayer signed exactly the challenge as a detached CMS with a legal entity's authentication key.
    const sign=signed.find(r=>r.module==='kz.gov.pki.knca.basics');
    assert.equal(sign.method,'sign');assert.equal(sign.args.data,CHALLENGE.data);assert.equal(sign.args.format,'cms');
    assert.equal(sign.args.signingParams.encapsulate,false);assert.ok(sign.args.signerParams.extKeyUsageOids.includes('1.2.398.3.3.4.1.2'));
    assert.deepEqual(sent,{challengeId:CHALLENGE.challengeId,cms:'TUlJRVhBTVBMRQ=='});
  } finally {await browser.close();}
});
