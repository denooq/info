import {test} from 'node:test';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {createServer} from 'node:net';
import {mkdtemp,readFile,writeFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve,sep} from 'node:path';

test('HTTP intake: files upload without a kind, a chosen kind becomes a document, blocks are deleted and "Далее" restarts processing',async()=>{
  const root=await mkdtemp(join(tmpdir(),'customs-graph-http-'));assert.ok(resolve(root).startsWith(resolve(tmpdir())+sep+'customs-graph-http-'));
  await writeFile(join(root,'clock'),String(Math.floor(Date.now()/1000)));
  const socket=createServer();socket.listen(0,'127.0.0.1');await once(socket,'listening');const port=socket.address().port;await new Promise(r=>socket.close(r));
  const child=spawn('.local-tools/php/php.exe',['-S',`127.0.0.1:${port}`,'tests/support/review-api-router.php'],{env:{...process.env,CUSTOMS_TEST_RUNTIME:root},stdio:['ignore','ignore','pipe']});
  let stderr='';child.stderr.setEncoding('utf8').on('data',s=>{stderr+=s;});const base=`http://127.0.0.1:${port}`;let cookie='',state;
  async function call(path,method='GET',body){
    const form=body instanceof FormData;const response=await fetch(base+path,{method,headers:{Cookie:cookie,...(state?{'X-CSRF-Token':state.csrfToken}:{}),...(!form?{'Content-Type':'application/json'}:{})},body:body===undefined?undefined:form?body:JSON.stringify(body)});
    const payload=await response.json();if(response.headers.has('set-cookie'))cookie=response.headers.get('set-cookie').split(';')[0];return{response,payload};
  }
  try{
    let ready=false;for(let n=0;n<60;n++){try{if((await fetch(base+'/api/registry')).ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}assert.ok(ready,stderr);
    let r=await call('/api/session','POST');state=r.payload;
    const bytes=await readFile('reference/source-documents/example2/авиа.pdf');
    const upload=async(name,kind)=>{const body=new FormData();body.set('revision',String(state.dataRevision));if(kind)body.set('kind',kind);body.set('file',new Blob([bytes],{type:'application/pdf'}),name);return call('/api/documents','POST',body);};
    for(let i=0;i<2;i++){r=await upload(`sample${i}.pdf`);assert.equal(r.response.status,200,JSON.stringify(r.payload));state=r.payload;}
    assert.equal(state.documents.length,2);assert.ok(state.documents.every(d=>d.documentKind===null));assert.deepEqual(state.intake.blocks,[]);assert.equal(state.intake.pending,true);assert.equal(state.phase,'uploading');
    r=await upload('cmr.pdf','CMR');assert.equal(r.response.status,422);assert.equal(r.payload.error.code,'DOCUMENT_KIND_UNKNOWN');
    r=await upload('awb.pdf','02017');assert.equal(r.response.status,200);state=r.payload;
    assert.equal(state.intake.blocks.length,1);const block=state.intake.blocks[0];assert.equal(block.code,'02017');assert.equal(block.origin,'user');assert.equal(block.label,'awb.pdf');assert.ok(block.name);assert.equal(block.recordId,'fm-doc-'+block.id);
    r=await call('/api/upload-groups','POST',{revision:state.dataRevision,code:'04021'});assert.equal(r.response.status,404);
    assert.equal('uploadGroups' in state,false);
    r=await call(`/api/intake/blocks/${block.id}`,'DELETE',{revision:state.dataRevision-1});assert.equal(r.response.status,409);
    r=await call(`/api/intake/blocks/${block.id}`,'DELETE',{revision:state.dataRevision});assert.equal(r.response.status,200);state=r.payload;
    assert.equal(state.documents.length,2,'a file without listed documents is deleted');assert.deepEqual(state.intake.blocks,[]);
    r=await call(`/api/intake/blocks/${block.id}`,'DELETE',{revision:state.dataRevision});assert.equal(r.response.status,404);
    r=await call(`/api/documents/${state.documents[1].id}`,'DELETE',{revision:state.dataRevision});assert.equal(r.response.status,200);state=r.payload;assert.equal(state.documents.length,1);
    assert.equal(state.graphProjection.graphs.length,57);
    r=await call('/api/review/complete','POST',{revision:state.dataRevision});assert.equal(r.response.status,409);
    r=await call('/api/intake/next','POST',{});assert.equal(r.response.status,200);state=r.payload;
    assert.equal(state.phase,'recognizing');assert.ok(state.jobs.some(j=>j.kind==='ocr'&&j.status==='queued'));
  }finally{if(child.exitCode===null){child.kill();await once(child,'exit');}await rm(root,{recursive:true,force:true});}
});
