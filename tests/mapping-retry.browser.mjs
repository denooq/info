import {test} from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFile} from 'node:fs/promises';
import {chromium,expect} from '@playwright/test';
import {resolve,sep} from 'node:path';

test('mapping failure is distinct from missing fields and retry reuses OCR without creating OCR jobs',async()=>{
  const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php'],{encoding:'utf8'}));
  const session=fixture.state;
  session.phase='reviewing';
  session.documents=[{id:'file-invoice',name:'инвойс.pdf',mime:'application/pdf',size:1024,pages:1,status:'recognized',documentKind:'04021'}];
  session.error={code:'MAPPING_CONTEXT_LIMIT',message:'Полный запрос сопоставления превышает безопасный лимит контекста.',details:{measuredBytes:194000,limitBytes:180000}};
  session.mappingWindowProgress={completed:0};
  session.jobs=session.documents.map(document=>({id:`ocr-${document.id}`,kind:'ocr',documentId:document.id,status:'done'}));
  session.jobs.push({id:'mapping-failed',kind:'mapping',status:'failed',error:session.error});
  const fields=JSON.parse(await readFile('resources/registry/fields.v1.json','utf8'));
  const catalogs=JSON.parse(await readFile('resources/registry/catalogs.v1.json','utf8'));
  const graphs=JSON.parse(await readFile('resources/registry/graphs.im40.v2.json','utf8'));
  const editors=JSON.parse(await readFile('resources/registry/graph-editors.im40.v3.json','utf8'));
  const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  let retryBody=null;let pollAfterRetry=0;
  try{
    const page=await browser.newPage({viewport:{width:1440,height:960}});
    await page.route('http://mapping-retry.test/**',async route=>{
      const url=new URL(route.request().url());
      if(url.pathname==='/api/registry')return route.fulfill({json:{fields,catalogs,graphs,editors}});
      if(url.pathname==='/api/session'){
        if(session.phase==='recognizing'){
          pollAfterRetry++;
          if(pollAfterRetry>1){session.phase='reviewing';session.error=null;session.jobs=session.jobs.map(job=>job.kind==='mapping'?{...job,status:'done',error:null}:job);session.mappingWindowProgress={completed:3,calls:3,inputBytes:420000};}
        }
        return route.fulfill({json:session});
      }
      if(url.pathname==='/api/recognize'&&route.request().method()==='POST'){
        retryBody=route.request().postDataJSON();
        session.phase='recognizing';session.error=null;session.mappingWindowProgress={completed:0};
        session.jobs=session.jobs.filter(job=>job.kind==='ocr');
        session.jobs.push({id:'mapping-retry',kind:'mapping',status:'queued',error:null});
        return route.fulfill({json:session});
      }
      if(url.pathname==='/api/rates')return route.fulfill({json:session});
      const root=resolve('public/assets-app');
      const path=url.pathname==='/'?resolve(root,'index.html'):resolve(root,'.'+url.pathname.replace(/^\/assets-app/,''));
      assert.ok(path.startsWith(root+sep));
      return route.fulfill({contentType:path.endsWith('.js')?'application/javascript':path.endsWith('.css')?'text/css':'text/html',body:await readFile(path)});
    });
    await page.goto('http://mapping-retry.test/');
    await page.getByRole('heading',{name:'Проверьте данные декларации',exact:true}).waitFor();
    await expect(page.locator('.mapping-failure')).toContainText('Сопоставление документов остановилось');
    await expect(page.locator('.mapping-failure')).toContainText(/194.?000 байт/);
    await page.getByRole('button',{name:'Повторить сопоставление',exact:true}).click();
    await expect(page.locator('.mapping-progress')).toContainText('Сопоставляем распознанные документы');
    assert.deepEqual(retryBody,{retry:true,mappingOnly:true});
    await expect(page.locator('.mapping-progress')).toHaveCount(0,{timeout:8000});
    await expect(page.getByRole('heading',{name:'Проверьте данные декларации',exact:true})).toBeVisible();
    assert.equal(session.jobs.filter(job=>job.kind==='ocr').length,session.documents.length,'Retry must keep existing OCR jobs without adding new ones.');
    assert.equal(session.jobs.filter(job=>job.kind==='mapping').at(-1).status,'done');
  }finally{await browser.close();}
});

test('four-window contract failures show one safe status and keep user edits across OCR-only retry',async()=>{
  const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php'],{encoding:'utf8'}));
  const session=fixture.state;
  session.phase='reviewing';
  session.documents=['invoice.pdf','contract.pdf','transit.pdf','cmr.pdf'].map((name,index)=>({id:`file-${index+1}`,name,mime:'application/pdf',size:1024,pages:1,status:'recognized',documentKind:['04021','03011','09013','02015'][index]}));
  session.jobs=[...session.documents.map(document=>({id:`ocr-${document.id}`,kind:'ocr',documentId:document.id,status:'done'})),...Array.from({length:4},(_,index)=>({id:`mapping-${index+1}`,kind:'mapping',status:'done'}))];
  session.graphMappingOutcome='completed_with_errors';
  session.graphMappingFailures=Array.from({length:4},(_,index)=>({code:'GRAPH_MAPPING_SCHEMA',window:index,requestBytes:42000,mappingModel:'mistral-small-2603',diagnostics:{schemaStage:'local_contract',schemaKeyword:'type',dataPath:['results',index,'values'],schemaExpectedType:['object'],schemaActualType:'array'}}));
  session.mappingWindowProgress={completed:4,lastWindow:{index:3,count:4},calls:12,attemptedCalls:12,repairs:8,inputBytes:168000,effectiveContextBytes:180000};
  session.error=null;
  session.candidates={};
  session.evidence={};
  const massAddress='goods/goods-1/grossMass';
  session.draft.goods[0].grossMass='27400';
  session.draft.fieldStates[massAddress]={status:'manual',candidateId:null,evidenceIds:[]};
  const currencyAddress='declaration/_/invoiceCurrency';
  session.draft.declaration.invoiceCurrency='USD';
  session.draft.fieldStates[currencyAddress]={status:'manual',candidateId:null,evidenceIds:[]};
  const fields=JSON.parse(await readFile('resources/registry/fields.v1.json','utf8'));
  session.graphProjection.editors.find(editor=>editor.graphId==='35').inputs.find(input=>input.fieldId==='goods.grossMass').value='27400';
  session.graphProjection.editors.find(editor=>editor.graphId==='22').inputs.find(input=>input.fieldId==='declaration.invoiceCurrency').value='USD';
  const catalogs=JSON.parse(await readFile('resources/registry/catalogs.v1.json','utf8'));
  const graphs=JSON.parse(await readFile('resources/registry/graphs.im40.v2.json','utf8'));
  const editors=JSON.parse(await readFile('resources/registry/graph-editors.im40.v3.json','utf8'));
  const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  let retryBody=null;let pollAfterRetry=0;
  try{
    const page=await browser.newPage({viewport:{width:1440,height:960}});
    await page.route('http://four-window-failure.test/**',async route=>{
      const url=new URL(route.request().url());
      if(url.pathname==='/api/registry')return route.fulfill({json:{fields,catalogs,graphs,editors}});
      if(url.pathname==='/api/session'){
        if(session.phase==='recognizing'){
          pollAfterRetry++;
          if(pollAfterRetry>1){session.phase='reviewing';session.graphMappingOutcome='completed_with_errors';session.jobs=session.jobs.map(job=>job.kind==='mapping'?{...job,status:'done'}:job);session.mappingWindowProgress={...session.mappingWindowProgress,completed:4};}
        }
        return route.fulfill({json:session});
      }
      if(url.pathname==='/api/recognize'&&route.request().method()==='POST'){
        retryBody=route.request().postDataJSON();
        session.phase='recognizing';session.graphMappingOutcome='running';
        session.jobs=session.jobs.map(job=>job.kind==='mapping'?{...job,status:'queued'}:job);
        return route.fulfill({json:session});
      }
      if(url.pathname==='/api/rates')return route.fulfill({json:session});
      const root=resolve('public/assets-app');
      const path=url.pathname==='/'?resolve(root,'index.html'):resolve(root,'.'+url.pathname.replace(/^\/assets-app/,''));
      assert.ok(path.startsWith(root+sep));
      return route.fulfill({contentType:path.endsWith('.js')?'application/javascript':path.endsWith('.css')?'text/css':'text/html',body:await readFile(path)});
    });
    await page.goto('http://four-window-failure.test/');
    const failure=page.locator('.mapping-failure');
    await expect(failure).toHaveCount(1);
    await expect(failure).toContainText('GRAPH_MAPPING_SCHEMA');
    await expect(failure).toContainText('Причины по окнам (4)');
    await expect(failure).toContainText('Обработано окон: 4');
    await expect(page.locator('.field-error')).toHaveCount(0);
    await expect(page.locator('#field-goods-goods-1-grossMass')).toHaveValue('27400');
    await expect(page.locator('#field-declaration-_-invoiceCurrency')).toHaveValue('USD');
    await failure.locator('button').click();
    await expect(page.locator('.mapping-progress')).toBeVisible();
    assert.deepEqual(retryBody,{retry:true,mappingOnly:true});
    await expect(page.locator('.mapping-progress')).toHaveCount(0,{timeout:8000});
    await expect(page.locator('.mapping-failure')).toHaveCount(1);
    await expect(page.locator('#field-goods-goods-1-grossMass')).toHaveValue('27400');
    await expect(page.locator('#field-declaration-_-invoiceCurrency')).toHaveValue('USD');
    assert.equal(session.jobs.filter(job=>job.kind==='ocr').length,4,'Retry must retain the four completed OCR jobs.');
    assert.equal(session.jobs.filter(job=>job.kind==='mapping').length,4,'Retry must queue mapping only.');
    assert.equal(session.mappingWindowProgress.calls,12);
    assert.equal(session.mappingWindowProgress.repairs,8);
  }finally{await browser.close();}
});

test('Mistral 3051 safe diagnostics appear in one mapping status',async()=>{
  const fixture=JSON.parse(execFileSync('.local-tools/php/php.exe',['tests/support/create-review-session.php'],{encoding:'utf8'}));
  const session=fixture.state;
  session.phase='reviewing';
  session.documents=[{id:'file-invoice',name:'инвойс.pdf',mime:'application/pdf',size:1024,pages:1,status:'recognized',documentKind:'04021'}];
  session.error={code:'MISTRAL_REQUEST',message:'Mistral отклонил запрос.',details:{providerStatus:400,providerCode:'3051',providerType:'invalid_request_invalid_args',providerParam:'messages[1].content',providerMessage:'Invalid arguments for messages[1].content',mappingModel:'mistral-small-2603',requestBytes:179899}};
  session.jobs=[{id:'ocr-file-invoice',kind:'ocr',documentId:'file-invoice',status:'done'},{id:'mapping-failed',kind:'mapping',status:'failed',error:session.error}];
  const fields=JSON.parse(await readFile('resources/registry/fields.v1.json','utf8'));
  const catalogs=JSON.parse(await readFile('resources/registry/catalogs.v1.json','utf8'));
  const graphs=JSON.parse(await readFile('resources/registry/graphs.im40.v2.json','utf8'));
  const editors=JSON.parse(await readFile('resources/registry/graph-editors.im40.v3.json','utf8'));
  const browser=await chromium.launch({channel:'msedge',headless:true,timeout:10000});
  try{
    const page=await browser.newPage({viewport:{width:1440,height:960}});
    await page.route('http://mapping-diagnostic.test/**',async route=>{
      const url=new URL(route.request().url());
      if(url.pathname==='/api/registry')return route.fulfill({json:{fields,catalogs,graphs,editors}});
      if(url.pathname==='/api/session')return route.fulfill({json:session});
      if(url.pathname==='/api/rates')return route.fulfill({json:session});
      const root=resolve('public/assets-app');
      const path=url.pathname==='/'?resolve(root,'index.html'):resolve(root,'.'+url.pathname.replace(/^\/assets-app/,''));
      assert.ok(path.startsWith(root+sep));
      return route.fulfill({contentType:path.endsWith('.js')?'application/javascript':path.endsWith('.css')?'text/css':'text/html',body:await readFile(path)});
    });
    await page.goto('http://mapping-diagnostic.test/');
    await page.getByRole('heading',{name:'Проверьте данные декларации',exact:true}).waitFor();
    const status=page.locator('.mapping-failure');
    await expect(status).toContainText('HTTP 400, код 3051');
    await expect(status).toContainText('Параметр: messages[1].content');
    await expect(status).toContainText('Причина Mistral: Invalid arguments for messages[1].content');
    await expect(page.locator('.mapping-failure')).toHaveCount(1);
    await expect(page.locator('.field-error')).toHaveCount(0);
  }finally{await browser.close();}
});
