import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { ApiError, authToken, onAuthLost, rememberAuth, request, type AuthState } from './api';
import { LoginPage } from './LoginPage';
import { DocumentsTab } from './DocumentsTab';
import { ReviewPage } from './ReviewPage';
import { CalculationPage } from './CalculationPage';
import { DeclarationsScreen, NEW_DT40_CONFIRM, Preloader, SideMenu, TabBar, draftTitle, type Overlay, type View } from './AppShell';
import { mergeValidation, type DataTab } from './ReviewPage';
import { lockedReason, tabStates, TABS, type Tab } from './tabs';
import { QuestionsTab, questionId } from './QuestionsTab';
import type { Session, Registry, FieldChange, UploadFailure } from './types';
import {rateRequestKey,ratesComplete} from './ExchangeRates';
import {failedFiles,recognitionKey,recognitionProgress,recognitionDetails,retryNote,UNRECOGNIZED_CONFIRM} from './recognition';
import './style.css';
import { Notification } from './Notification';
import { useConfirm } from './Modal';

function App({auth,onLogout}:{auth:AuthState;onLogout:()=>void}) {
  const [session,setSession]=useState<Session|null>(null); const current=useRef<Session|null>(null);
  const [ratesLoading,setRatesLoading]=useState(false);const [ratesError,setRatesError]=useState('');const lastRateRequest=useRef<string|null>(null);
  const [busy,setBusy]=useState(false); const blocking=useRef(0); const tail=useRef<Promise<unknown>>(Promise.resolve());
  const [errors,setErrors]=useState<string[]>([]); const [fatal,setFatal]=useState<string|null>(null);
  const [uploadFailures,setUploadFailures]=useState<UploadFailure[]>([]);
  const [connection,setConnection]=useState<{code:string;message:string}|null>(null);
  const [registry,setRegistry]=useState<Registry|null>(null); const [page,setPage]=useState<Page|null>(null);
  const [awaitingRecognition,setAwaitingRecognition]=useState(false);const recognitionTarget=useRef<string|null>(null);const continueAfterRecognition=useRef(false);
  const [reviewTab,setReviewTab]=useState<DataTab|'questions'>('parties');const [view,setView]=useState<View|null>(null);const [menuCollapsed,setMenuCollapsed]=useState(false);
  const [overlay,setOverlay]=useState<Overlay|null>(null);const [modal,confirm]=useConfirm();const recognitionOverlay=useRef<Overlay|null>(null);
  const update=useCallback((value:Session)=>{current.current=value;setSession(value);},[]);
  function startBlocking(){blocking.current++;setBusy(true);}
  function stopBlocking(){blocking.current--;setBusy(blocking.current>0);}
  function connectionError(error:unknown) {
    if(error instanceof ApiError && ['SESSION_REQUIRED','SESSION_EXPIRED'].includes(error.code)) setConnection({code:error.code,message:error.message});
    else if(!(error instanceof ApiError)) setConnection({code:'CONNECTION_ERROR',message:'Не удалось связаться с сервером. Введённые данные остаются на странице.'});
  }
  function mutate(operation:(active:Session)=>Promise<Session>,blockUI=true):Promise<void> {
    if(blockUI)startBlocking();
    const task=tail.current.then(async()=>{
      const active=current.current;
      if(!active)throw new Error('Текущая сессия ещё не загружена.');
      try {const next=await operation(active);update(next);setConnection(null);}
      catch(error){connectionError(error);throw error;}
    });
    const settled=task.finally(()=>{if(blockUI)stopBlocking();});
    tail.current=settled.then(()=>undefined,()=>undefined);
    return settled;
  }
  const initialize=useCallback(async()=>{
    setFatal(null);
    try {update(await request<Session>('/api/session'));setConnection(null);}
    catch(error) {
      if(current.current){connectionError(error);return;}
      if(error instanceof ApiError && [401,410].includes(error.status)) {
        try {update(await request<Session>('/api/session',{method:'POST'},authToken()));}
        catch(createError){setFatal((createError as Error).message);}
      } else setFatal((error as Error).message);
    }
  },[update]);
  useEffect(()=>{void initialize();},[initialize]);
  useEffect(()=>{if(!awaitingRecognition)recognitionOverlay.current=null;},[awaitingRecognition]);
  // A new empty session starts on the declarations screen; a session with documents opens DT40 straight away.
  // The site root is the "Декларация" screen with the expanded menu; the open draft lives at #dt40, so a reload keeps it
  // and the browser "Back" returns to the declarations.
  useEffect(()=>{if(!session||view!==null)return;const draft=window.location.hash===DRAFT_HASH;setView(draft?'dt40':'declarations');setMenuCollapsed(draft);},[session,view]);
  useEffect(()=>{const sync=()=>{const draft=window.location.hash===DRAFT_HASH;setView(draft?'dt40':'declarations');setMenuCollapsed(draft);};window.addEventListener('hashchange',sync);return()=>window.removeEventListener('hashchange',sync);},[]);
  useEffect(()=>{const open=(event:Event)=>openTab((event as CustomEvent<Tab>).detail);window.addEventListener('customs-open-tab',open);return()=>window.removeEventListener('customs-open-tab',open);});
  useEffect(()=>{const open=()=>setPage('review');window.addEventListener('customs-open-review',open);return()=>window.removeEventListener('customs-open-review',open);},[]);
  useEffect(()=>{void request<Registry>('/api/registry').then(setRegistry).catch(e=>setFatal(e.message));},[]);
  useEffect(()=>{
    if(!session)return;
    const key=recognitionKey(session);const progress=recognitionProgress(session);
    if(progress.active){recognitionTarget.current??=key;recognitionOverlay.current??={label:(session.intake?.blocks.length??0)>0?MAPPING_LABEL:CLASSIFY_LABEL,startedAt:Date.now()};setAwaitingRecognition(true);}
    else if(recognitionTarget.current!==null) {
      if(recognitionTarget.current!==key){recognitionTarget.current=null;setAwaitingRecognition(false);}
      else if(progress.terminal){
        recognitionTarget.current=null;setAwaitingRecognition(false);setPage('documents');
        // "Распознать" after a changed set: once the set is processed again, go on to the review in the same click.
        if(continueAfterRecognition.current){continueAfterRecognition.current=false;if(!session.error&&!session.intake?.error)window.setTimeout(()=>void next(),0);}
      }
    }
  },[session]);
  useEffect(()=>{
    if(!session || session.phase!=='recognizing')return;
    let mounted=true;let inFlight=false;const controller=new AbortController();
    const timer=window.setInterval(()=>{
      if(inFlight||!current.current)return;inFlight=true;
      const snapshot=current.current;const key=recognitionKey(snapshot);
      void request<Session>('/api/session',{signal:controller.signal}).then(value=>{
        // Progress does not bump dataRevision: also check session, file set and effect lifetime.
        if(mounted&&current.current?.dataRevision===snapshot.dataRevision&&recognitionKey(current.current)===key&&recognitionKey(value)===key&&value.dataRevision>=snapshot.dataRevision){update(value);setConnection(null);}
      }).catch(error=>{if(mounted)connectionError(error);}).finally(()=>{inFlight=false;});
    },2500);
    return ()=>{mounted=false;controller.abort();window.clearInterval(timer);};
  },[session?.phase,session?.jobs,update]);
  async function refreshRates(force=false) {
    setRatesLoading(true);setRatesError('');
    try {await mutate(active=>request<Session>('/api/rates',{method:'POST',body:JSON.stringify({revision:active.dataRevision,force})},active.csrfToken),false);}
    catch(error){setRatesError((error as Error).message);}finally{setRatesLoading(false);}
  }
  const rateKey=session?.capabilities?.nbkRates && ['reviewing','calculation','calculated'].includes(session.phase)?rateRequestKey(session):null;
  useEffect(()=>{
    if(!rateKey || !session || ratesLoading || lastRateRequest.current===rateKey)return;
    lastRateRequest.current=rateKey;
    if(!ratesComplete(session))void refreshRates();
  },[rateKey,ratesLoading]);
  async function reconnect() {
    setErrors([]);
    try {await mutate(()=>request<Session>('/api/session'));} catch { /* Keep the current form and its unsaved inputs. */ }
  }
  async function newSession() {
    startBlocking();
    try {await tail.current;recognitionTarget.current=null;continueAfterRecognition.current=false;recognitionOverlay.current=null;setAwaitingRecognition(false);update(await request<Session>('/api/session',{method:'POST'},authToken()));setConnection(null);setErrors([]);setUploadFailures([]);setPage('documents');}
    catch(error){setErrors([(error as Error).message]);}finally{stopBlocking();}
  }
  /** Files without a kind are split and classified automatically; the documents tab attaches one file with a chosen kind. */
  async function upload(files:File[],kind?:string):Promise<UploadFailure[]> {
    if(!current.current || blocking.current>0 || files.length===0)return [];
    startBlocking();const failures:UploadFailure[]=[];setErrors([]);const startedAt=Date.now();
    setUploadFailures(previous=>previous.filter(f=>!files.some(file=>file.name===f.name)));
    try {
      for(const [index,file] of files.entries())try {
        setOverlay({label:kind?'Прикрепляем документ':CLASSIFY_LABEL,details:`Загружаем файл ${index+1} из ${files.length}: ${file.name}`,startedAt});
        await mutate(active=>{const body=new FormData();body.set('revision',String(active.dataRevision));if(kind)body.set('kind',kind);body.set('file',file);return request<Session>('/api/documents',{method:'POST',body},active.csrfToken);},false);
      }catch(error){failures.push({name:file.name,message:(error as Error).message,kind});}
      setUploadFailures(previous=>[...previous,...failures]);
    }finally{setOverlay(null);stopBlocking();}
    return failures;
  }
  /** Dropped or chosen files: upload, then split them into documents right away while the set is still new. */
  async function uploadAndClassify(files:File[]) {
    const failures=await upload(files);
    if(failures.length<files.length&&current.current?.phase==='uploading')await recognize();
  }
  async function remove(id:string) {
    setErrors([]);
    try {await mutate(active=>request<Session>(`/api/documents/${id}`,{method:'DELETE',body:JSON.stringify({revision:active.dataRevision})},active.csrfToken));}
    catch(error){setErrors([(error as Error).message]);}
  }
  async function removeBlock(id:string) {
    setErrors([]);
    try {await mutate(active=>request<Session>(`/api/intake/blocks/${id}`,{method:'DELETE',body:JSON.stringify({revision:active.dataRevision})},active.csrfToken));}
    catch(error){setErrors([(error as Error).message]);}
  }
  /** "Далее" on the documents step: the server either opens the review or processes the changed set again. */
  async function next() {
    if(blocking.current>0||!current.current||recognitionProgress(current.current).active)return;
    setErrors([]);setUploadFailures([]);
    const changed=current.current.intake?.pending??false;
    if(changed){recognitionTarget.current=recognitionKey(current.current);continueAfterRecognition.current=true;startRecognition(MAPPING_LABEL);}
    setOverlay({label:MAPPING_LABEL,startedAt:Date.now()});
    try {await mutate(active=>request<Session>('/api/intake/next',{method:'POST',body:JSON.stringify({})},active.csrfToken));if(current.current?.phase==='reviewing'){recognitionTarget.current=null;continueAfterRecognition.current=false;setAwaitingRecognition(false);setReviewTab(current.current.access?.graphs==='locked'||current.current.access?.questions==='wait'?'questions':'parties');setPage('review');}}
    catch(error){recognitionTarget.current=null;continueAfterRecognition.current=false;setAwaitingRecognition(false);setErrors([(error as Error).message]);}
    finally{setOverlay(null);}
  }
  async function recognize() {
    if(blocking.current>0||!current.current||recognitionProgress(current.current).active)return;
    setErrors([]);startRecognition(CLASSIFY_LABEL);recognitionTarget.current=recognitionKey(current.current);
    try {await mutate(active=>request<Session>('/api/recognize',{method:'POST',body:JSON.stringify({retry:true})},active.csrfToken));}
    catch(error){recognitionTarget.current=null;setAwaitingRecognition(false);setErrors([(error as Error).message]);}
  }
  async function retryMapping() {
    if(blocking.current>0||!current.current||recognitionProgress(current.current).active)return;
    setErrors([]);setPage('review');recognitionTarget.current=recognitionKey(current.current);startRecognition('Повторяем сопоставление документов');
    try {await mutate(active=>request<Session>('/api/recognize',{method:'POST',body:JSON.stringify({retry:true,mappingOnly:true})},active.csrfToken));}
    catch(error){recognitionTarget.current=null;setAwaitingRecognition(false);setErrors([(error as Error).message]);}
  }
  async function change(change:FieldChange) {
    setErrors([]);
    // Blur saves are queued without disabling the button the user is clicking.
    await mutate(active=>change.requiredDocumentKind||change.recordKind
      ?request<Session>('/api/entities',{method:'POST',body:JSON.stringify({revision:active.dataRevision,scope:'document',action:change.recordKind?'record':'required',kind:change.recordKind??change.requiredDocumentKind,...(change.recordId?{recordId:change.recordId}:{}),...(change.recordFileId?{fileId:change.recordFileId}:{}),fieldId:change.fieldId,value:change.value})},active.csrfToken)
      :request<Session>('/api/draft',{method:'PATCH',body:JSON.stringify({revision:active.dataRevision,changes:[change]})},active.csrfToken),false);
  }
  /** An answer on the «Опросник» tab; `exclude` confirms that filled graphs go to OMIT. */
  async function answerFact(key:string,value:string,exclude:boolean) {
    setErrors([]);
    await mutate(active=>request<Session>('/api/facts',{method:'PATCH',body:JSON.stringify({revision:active.dataRevision,key,value,exclude})},active.csrfToken),false);
  }
  /** A dependent graph links to its question: open «Опросник» and focus it. */
  function openQuestion(key:string) {
    void openTab('questions').then(()=>window.setTimeout(()=>{const target=document.getElementById(questionId(key));target?.scrollIntoView({block:'center'});target?.focus({preventScroll:true});},0));
  }
  /** Editor set of one graph (pencil «Сохранить»): all changes in one request, so the graph is saved as a whole. */
  async function changeMany(changes:FieldChange[]) {
    setErrors([]);
    await mutate(active=>request<Session>('/api/draft',{method:'PATCH',body:JSON.stringify({revision:active.dataRevision,changes})},active.csrfToken),false);
  }
  async function entity(body:Record<string,unknown>) {
    setErrors([]);
    const path=body.action==='distribute-gross'?'/api/goods/distribute-gross':body.action==='tnved-advice'?'/api/goods/tnved-advice':'/api/entities';
    await mutate(active=>request<Session>(path,{method:'POST',body:JSON.stringify({...body,revision:active.dataRevision})},active.csrfToken));
  }
  async function calculate() {
    setErrors([]);
    setOverlay({label:CALCULATION_LABEL,startedAt:Date.now()});
    try {await mutate(active=>request<Session>('/api/calculate',{method:'POST',body:JSON.stringify({revision:active.dataRevision})},active.csrfToken));setPage('calculation');}
    catch(error){setErrors([(error as Error).message]);}finally{setOverlay(null);}
  }
  async function validate() {
    setErrors([]);
    try {await mutate(()=>request<Session>('/api/session'));}
    catch(error){setErrors([(error as Error).message]);}
  }
  async function manualRate(currency:string,value:string,reason:string) {
    if(!session)return;
    await mutate(active=>request<Session>('/api/rates/manual',{method:'POST',body:JSON.stringify({revision:active.dataRevision,currency,value,reason})},active.csrfToken),false);
  }
  async function enterCalculation() {
    setErrors([]);
    setOverlay({label:CALCULATION_LABEL,startedAt:Date.now()});
    try{await mutate(active=>request<Session>('/api/review/complete',{method:'POST',body:JSON.stringify({revision:active.dataRevision})},active.csrfToken));setPage('calculation');}
    catch(error){setErrors([(error as Error).message]);}finally{setOverlay(null);}
  }
  function startRecognition(label:string){recognitionOverlay.current={label,startedAt:Date.now()};setAwaitingRecognition(true);}
  /** "Новая ДТ40": an empty draft just opens; a draft with documents is replaced after a confirmation. */
  function createDt40(){void (async()=>{
    // Other tabs stay locked until documents exist, so documents are the only data a draft can hold.
    const dirty=!!session&&(session.documents.length>0||session.draft.documents.length>0);
    if(dirty&&!await confirm(NEW_DT40_CONFIRM))return;
    openDt40();if(dirty)await newSession();
  })();}
  function openDt40(){setView('dt40');setMenuCollapsed(true);if(window.location.hash!==DRAFT_HASH)window.history.pushState(null,'',DRAFT_HASH);}
  function openDeclarations(){setView('declarations');if(window.location.hash)window.history.pushState(null,'',window.location.pathname+window.location.search);}
  /** Tabs show the existing pages until their own content lands: the four data tabs share the review page. */
  async function openTab(tab:Tab) {
    if(!session||!states||states[tab]==='locked')return;
    if(tab==='documents'){setPage('documents');return;}
    // Leaving the documents with files that failed recognition needs an explicit confirmation.
    if(shown==='documents'&&session.phase!=='uploading'&&failedFiles(session).length>0&&!await confirm(UNRECOGNIZED_CONFIRM))return;
    if(tab==='result'){if(shown!=='calculation')void enterCalculation();return;}
    setReviewTab(tab);setPage('review');window.scrollTo({top:0});
  }
  const shown:Page=page??defaultPage(session);
  const validation=session?mergeValidation(session.reviewValidation??session.validation,session.calculationValidation):null;
  const states=session&&validation?tabStates(session,validation):null;
  const activeTab:Tab=shown==='documents'?'documents':shown==='review'?reviewTab:'result';
  const shownOverlay=overlay??(awaitingRecognition&&recognitionOverlay.current&&session?{...recognitionOverlay.current,details:recognitionDetails(session),note:retryNote(session,Date.now())}:null);
  const content=fatal?<Notification kind="error" id={`fatal|${fatal}`}><p>{fatal}</p><button className="primary" onClick={()=>{void initialize();void request<Registry>('/api/registry').then(setRegistry).catch(e=>setFatal(e.message));}}>Повторить подключение</button></Notification>
    :!session||!registry||!view||!states?<p className="loading" role="status">Подготавливаем временную сессию…</p>
    :view==='declarations'?<DeclarationsScreen onOpen={openDt40} onCreate={createDt40} busy={busy}/>
    :<><p className="crumbs">Декларация · ДТ40 · Импорт</p><h1 className="draft-title">{draftTitle(session.createdAt)}</h1><TabBar active={activeTab} states={states} reasons={Object.fromEntries(TABS.map(tab=>[tab.id,lockedReason(tab.id,session)]))} onSelect={openTab}/><div className="tab-pane" role="tabpanel" aria-labelledby={`tab-${activeTab}`}>
      {shown==='calculation'?<CalculationPage session={session} busy={busy} errors={errors} onRecalculate={()=>void calculate()}/>
      :shown==='review'&&reviewTab==='questions'?<QuestionsTab session={session} registry={registry} busy={busy} onAnswer={answerFact} onChange={change} onTab={tab=>void openTab(tab)}/>
      :shown==='review'?<ReviewPage session={session} registry={registry} tab={reviewTab as DataTab} onQuestion={openQuestion} onAnswer={answerFact} busy={busy} onChange={change} onChanges={changeMany} onEntity={entity} onTab={openTab} onCalculate={()=>void enterCalculation()} onRates={()=>void refreshRates(true)} onManualRate={manualRate} onRetryMapping={()=>void retryMapping()} ratesLoading={ratesLoading} ratesError={ratesError} errors={errors}/>
      :<DocumentsTab session={session} busy={busy} errors={errors} uploadFailures={uploadFailures} onUpload={uploadAndClassify} onAttach={(file,kind)=>upload([file],kind)} onRemoveBlock={id=>void removeBlock(id)} onRemoveFile={id=>void remove(id)} onRecognize={()=>void next()} onRetryKinds={()=>void recognize()} onChange={change}/>}
    </div></>;
  const connectionBody=connection?<><p>{connection.message}</p><p>{connection.code==='SESSION_EXPIRED'?'Серверные данные этой временной сессии больше недоступны. Новая сессия начнётся только по вашей кнопке.':'Откройте приложение по прежнему адресу и проверьте, что cookies разрешены. Проверка соединения не запускает повторное распознавание.'}</p><button className="secondary" disabled={busy} onClick={()=>void reconnect()}>Проверить сессию</button>{connection.code==='SESSION_EXPIRED' && <button className="text-button" disabled={busy} onClick={()=>void newSession()}>Начать новую сессию</button>}</>:null;
  const connectionBanner=connection?<div className="notification error session-connection" role="alert"><div className="notification-body">{connectionBody}</div></div>:null;
  return <><div className={`app-layout${menuCollapsed?' menu-collapsed':''}`} inert={!!shownOverlay}>
    <div className="app-glow app-glow-a" aria-hidden="true"/><div className="app-glow app-glow-b" aria-hidden="true"/><div className="app-glow app-glow-c" aria-hidden="true"/>
    <SideMenu user={auth} onLogout={onLogout} collapsed={menuCollapsed} view={view??'dt40'} onToggle={()=>setMenuCollapsed(value=>!value)} onDeclarations={openDeclarations} onDt40={openDt40} onReset={session?()=>{openDt40();void newSession();}:undefined} resetDisabled={busy}/>
    <main>
      {connection&&!shownOverlay&&<Notification kind="error" className="session-connection" id={`connection|${connection.code}`}>{connectionBody}</Notification>}
      {content}
    </main></div>
    {modal}
    {shownOverlay&&<Preloader overlay={shownOverlay}/>}
    {shownOverlay&&connectionBanner&&<div className="preloader-connection">{connectionBanner}</div>}
  </>;
}

const DRAFT_HASH='#dt40';
const CLASSIFY_LABEL='Определяем виды документов';
const MAPPING_LABEL='Распознаём документы и заполняем графы';
const CALCULATION_LABEL='Считаем платежи';

type Page='documents'|'review'|'calculation';

/** Page for the session phase when the user has not navigated. */
function defaultPage(session:Session|null):Page {
  const phase=session?.phase??'uploading';
  if(['calculation','calculated'].includes(phase))return 'calculation';
  if(phase==='reviewing')return 'review';
  return 'documents';
}

const EXPIRED_NOTICE='Сессия завершена. Войдите снова.';

/** Login first: without a login the app shows the login page; a lost login anywhere brings it back. */
function Root() {
  const [auth,setAuth]=useState<AuthState|null>(null);const [notice,setNotice]=useState('');const [failure,setFailure]=useState('');
  const accept=useCallback((state:AuthState)=>{rememberAuth(state);setAuth(state);},[]);
  const load=useCallback(async()=>{
    setFailure('');
    try{const me=await request<AuthState>('/api/auth/me');if(me.expired)setNotice(EXPIRED_NOTICE);accept(me);}
    catch(error){setFailure((error as Error).message);}
  },[accept]);
  useEffect(()=>{
    onAuthLost(code=>{setNotice(code==='AUTH_EXPIRED'?EXPIRED_NOTICE:'');void load();});
    void load();return()=>onAuthLost(null);
  },[load]);
  async function logout() {
    try{await request('/api/auth/logout',{method:'POST',body:JSON.stringify({})},authToken());}catch{/* The login page comes back either way. */}
    setNotice('');if(window.location.hash)window.history.replaceState(null,'',window.location.pathname+window.location.search);
    await load();
  }
  if(failure&&!auth)return <main><Notification kind="error" id={`auth|${failure}`}><p>{failure}</p><button className="primary" onClick={()=>void load()}>Повторить подключение</button></Notification></main>;
  if(!auth)return <main><p className="loading" role="status">Проверяем вход…</p></main>;
  if(!auth.authenticated)return <LoginPage auth={auth} notice={notice} onLogin={state=>{setNotice('');accept(state);}}/>;
  return <App key={auth.csrfToken} auth={auth} onLogout={()=>void logout()}/>;
}

createRoot(document.getElementById('root')!).render(<Root />);
