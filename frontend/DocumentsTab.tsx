import {useRef,useState} from 'react';
import {SourceButton} from './Controls';
import {DocumentKindSelector,type DocumentKind} from './DocumentKindSelector';
import {DocumentRecords,type PendingRow} from './DocumentRecords';
import {ACCEPT,fileSize} from './uploads';
import {failedFiles,recognitionProgress,UNRECOGNIZED_CONFIRM} from './recognition';
import type {FieldChange,Session,UploadFailure} from './types';
import {Notification} from './Notification';
import {useConfirm} from './Modal';

type Props={session:Session;busy:boolean;errors:string[];uploadFailures:UploadFailure[];
  onUpload:(files:File[])=>Promise<void>;onAttach:(file:File,kind:string)=>Promise<UploadFailure[]>;onRemoveBlock:(blockId:string)=>void;onRemoveFile:(id:string)=>void;
  onRecognize:()=>void;onRetryKinds:()=>void;onChange:(c:FieldChange)=>Promise<void>};

/**
 * The "Документы" tab: files dropped here are uploaded and split into documents right away; a document of a chosen
 * kind is always added together with its file; "Распознать" fills the graphs of the other tabs.
 */
export function DocumentsTab({session,busy:blocked,errors,uploadFailures,onUpload,onAttach,onRemoveBlock,onRemoveFile,onRecognize,onRetryKinds,onChange}:Props) {
  const input=useRef<HTMLInputElement>(null);const [dragging,setDragging]=useState(false);const [modal,confirm]=useConfirm();
  // Uploads and deletions wait while files are being recognized; the server rejects them too.
  const busy=blocked||recognitionProgress(session).active;
  const [kind,setKind]=useState<DocumentKind|null>(null);const [selectorKey,setSelectorKey]=useState(0);const [pending,setPending]=useState<PendingRow[]>([]);
  const take=(files:File[])=>{if(files.length&&!busy)void onUpload(files);};
  const blocks=session.intake?.blocks??[];
  const classified=new Set(blocks.map(block=>block.fileId));
  // Files uploaded after the first run are split only by "Распознать"; until then they are listed by name.
  const waiting=session.phase==='uploading'?[]:session.documents.filter(document=>!classified.has(document.id)&&!document.documentKind&&session.intake?.pending);
  const notRecognized=session.phase==='uploading'&&session.documents.length>0;
  const failed=session.phase==='uploading'?[]:failedFiles(session);
  const hasRows=blocks.length>0||pending.length>0||waiting.length>0;
  function add(){if(!kind)return;setPending(rows=>[{key:`${kind.code}-${Date.now()}`,kind},...rows]);setKind(null);setSelectorKey(k=>k+1);}
  async function attach(row:PendingRow,file:File){
    const failures=await onAttach(file,row.kind.code);
    if(failures.length===0)setPending(rows=>rows.filter(other=>other.key!==row.key));
  }
  return <section className="documents-tab" aria-labelledby="documents-heading"><h2 id="documents-heading" className="visually-hidden">Документы</h2>{modal}
    <div className={`drop-zone${dragging?' is-dragging':''}`} aria-label="Поле загрузки документов"
      onDragOver={e=>{e.preventDefault();if(!busy)setDragging(true);}} onDragLeave={()=>setDragging(false)}
      onDrop={e=>{e.preventDefault();setDragging(false);take(Array.from(e.dataTransfer.files));}}>
      <DocumentsIcon/>
      <p className="drop-title">Перетащите сюда документы</p>
      <p className="file-hint">Несколько файлов или один PDF со всем комплектом. Вид каждого документа определится автоматически.</p>
      <p className="or"><span/>или<span/></p>
      <button type="button" className="primary" disabled={busy} onClick={()=>input.current?.click()}>Выбрать документы</button>
      <input className="visually-hidden" ref={input} aria-label="Файлы документов" type="file" multiple accept={ACCEPT} disabled={busy} onChange={e=>{const files=Array.from(e.currentTarget.files??[]);e.currentTarget.value='';take(files);}}/>
      <p className="file-hint">PDF, JPG, PNG, XLSX · до {fileSize(session.limits.max_file_bytes)} на файл · до {session.limits.max_files} файлов</p>
    </div>
    {errors.length>0&&<Notification kind="error" id={`documents|${errors.join(' ')}`}>{errors.map((e,i)=><p key={i}>{e}</p>)}</Notification>}
    {notRecognized&&<Notification kind="warning" id={`kinds-pending|${session.documents.length}`}><p>Файлов загружено: {session.documents.length}. Виды документов ещё не определены.</p><button type="button" className="secondary" disabled={busy} onClick={onRetryKinds}>Определить виды документов</button></Notification>}
    <div className="add-document-row">
      <DocumentKindSelector key={selectorKey} label="Добавить документ из справочника" busy={busy} onSelect={setKind}/>
      <button type="button" className="primary" disabled={busy||!kind} onClick={add}>+ Добавить</button>
    </div>
    {hasRows
      ?<DocumentRecords session={session} busy={busy} pending={pending} waiting={waiting} onChange={onChange} onRemove={onRemoveBlock} onRemoveFile={onRemoveFile}
        onAttach={(row,file)=>void attach(row,file)} onDiscard={row=>setPending(rows=>rows.filter(other=>other.key!==row.key))}/>
      :!notRecognized&&<p className="muted documents-empty">Документов пока нет. Загрузите файлы или добавьте документ из справочника.</p>}
    {session.draft.documents.length>0&&<ShippingLists session={session} busy={busy} onChange={onChange}/>}
    {session.intake?.pending&&session.phase!=='uploading'&&<Notification kind="info" id={`intake-pending|${session.dataRevision}`}>Список документов изменён. «Распознать» обработает комплект заново, ваши правки в графах сохранятся.</Notification>}
    {uploadFailures.map((failure,i)=><Notification kind="error" className="upload-file-error" id={`upload|${failure.name}|${failure.message}`} key={`${failure.name}-${i}`}><strong>{failure.name}</strong>: {failure.message}</Notification>)}
    {session.intake?.error&&<Notification kind="error" id={`intake-error|${session.intake.error.message}`}>Виды документов не определены: {session.intake.error.message}</Notification>}
    {session.error&&<Notification kind="error" id={`session-error|${session.error.message}`}>{session.error.message}</Notification>}
    {failed.length>0&&<Notification kind="warning" className="unrecognized-files" id={`unrecognized|${failed.join(', ')}`}><p><strong>Не все документы распознаны.</strong> Не удалось распознать: {failed.join(', ')}. Данные из этих файлов не попадут в графы: загрузите файл заново или заполните графы вручную.</p></Notification>}
    <div className="tab-footer"><span className="muted">{pending.length>0?'Прикрепите файлы к добавленным документам или удалите эти строки.':''}</span>
      <button type="button" className="primary" disabled={busy||pending.length>0||notRecognized||session.documents.length===0} onClick={()=>void (async()=>{if(failed.length>0&&!await confirm(UNRECOGNIZED_CONFIRM))return;onRecognize();})()}>Распознать</button></div>
  </section>;
}

/** Pages of the files attached to a graph 44 record: the default number of sheets of a list. */
function filePages(session:Session,row:Record<string,unknown>):number|null {
  const ids=Array.isArray(row.documentIds)?row.documentIds.map(String):[];
  const total=session.documents.filter(file=>ids.includes(file.id)).reduce((sum,file)=>sum+(file.pages||0),0);
  return total>0?total:null;
}

/** One document in the «Перечни» window: a «Перечень» check and the number of sheets, filled from the file pages when checked. */
function ListRow({kind,number,initial,pages,onChange}:{kind:string;number:string;initial:string;pages:number|null;onChange:(value:string)=>void}) {
  const [checked,setChecked]=useState(initial!=='');const [value,setValue]=useState(initial);
  const put=(next:string)=>{setValue(next);onChange(next);};
  return <div className="lists-editor-row">
    <label className="lists-editor-check"><input type="checkbox" checked={checked} aria-label={`Перечень ${kind} ${number}`} onChange={event=>{setChecked(event.target.checked);put(event.target.checked?(value||String(pages??1)):'');}}/><span>{kind} · {number||'б/н'}</span></label>
    {checked?<input type="number" min={1} step={1} inputMode="numeric" aria-label={`Листов перечня ${kind} ${number}`} value={value} onChange={event=>put(event.target.value)}/>:<span className="muted">не перечень</span>}
  </div>;
}

/**
 * Graph 4 under the documents table (prod DT-04, UI-08): «lists / sheets», read only, calculated from the documents of
 * graph 44 marked as lists submitted with the declaration (RULE-04-01). «Перечни» marks them; a packing list is not marked automatically.
 */
function ShippingLists({session,busy,onChange}:{session:Session;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const [modal,confirm]=useConfirm();const d=session.draft.declaration;const records=session.draft.documents;
  const marked=records.filter(row=>typeof row.listSheets==='number'&&row.listSheets>0);
  const value=d.specificationsApplicable===true?`${String(d.specificationDocuments??'')}/${String(d.specificationSheets??'')}`:'';
  const errors=session.validation.errors.filter(error=>error.graphId==='4');
  async function edit() {
    const sheets:Record<string,string>={};
    for(const row of records)sheets[row.id]=typeof row.listSheets==='number'?String(row.listSheets):'';
    const body=<><p>Отметьте документы графы 44, которые подаются вместе с декларацией как перечни или отгрузочные спецификации. Число листов берётся из страниц файла, его можно поправить. Обычный упаковочный лист не отмечается.</p>
      <div className="lists-editor">{records.map(row=><ListRow key={row.id} kind={String(row.kind??'')} number={String(row.number??'')} initial={sheets[row.id]} pages={filePages(session,row)} onChange={value=>{sheets[row.id]=value;}}/>)}</div></>;
    if(!await confirm({title:'Перечни к декларации · графа 4',body,confirm:'Сохранить'}))return;
    for(const row of records){
      const next=sheets[row.id].trim()===''?null:Number(sheets[row.id]);const current=typeof row.listSheets==='number'?row.listSheets:null;
      if(next!==current)await onChange({fieldId:'document.listSheets',entityId:row.id,value:next===null?null:String(next),recordKind:String(row.kind),recordId:row.id});
    }
  }
  const rows=marked.map(row=>({key:row.id,document:`${String(row.kind??'')} · ${String(row.number??'б/н')}`,value:`${String(row.listSheets)} л.`,current:true}));
  return <div className={`shipping-lists${value?'':' is-omitted'}`} data-graph="4" id="graph-4">{modal}
    <span className="shipping-lists-label">Графа 4 · Отгрузочные спецификации</span>
    <span className="shipping-lists-value" aria-label="Значение графы 4">{value||'не заполняется — перечней нет'}</span>
    {rows.length>0&&<SourceButton rows={rows} label="Источники графы 4"/>}
    <button type="button" className="text-button" disabled={busy} onClick={()=>void edit()}>Перечни…</button>
    {errors.map(error=><Notification key={`${error.address}|${error.code}`} kind="error" id={`graph4|${error.address}|${error.code}`} code={error.rule??error.code}>{error.message}</Notification>)}
  </div>;
}

function DocumentsIcon() {
  return <svg className="document-icon" width="70" height="80" viewBox="0 0 70 80" aria-hidden="true"><rect x="14" y="8" width="44" height="58" fill="#fff" stroke="#c7cfdf" transform="rotate(8 36 37)"/><rect x="10" y="10" width="44" height="58" fill="#fff" stroke="#c7cfdf" transform="rotate(-6 32 39)"/><path d="M14 6h30l12 12v54H14z" fill="#fff" stroke="#555" strokeWidth="1.5"/><path d="M44 6v12h12" fill="none" stroke="#555" strokeWidth="1.5"/><path d="M22 30h26M22 37h26M22 44h26M22 51h18" stroke="#555" strokeWidth="1.5"/></svg>;
}
