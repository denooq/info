import {useRef,useState} from 'react';
import {DocumentKindSelector,type DocumentKind} from './DocumentKindSelector';
import {DocumentRecords,type PendingRow} from './DocumentRecords';
import {ACCEPT,fileSize} from './uploads';
import {failedFiles,recognitionProgress,UNRECOGNIZED_CONFIRM} from './recognition';
import type {FieldChange,Session,UploadFailure} from './types';

type Props={session:Session;busy:boolean;errors:string[];uploadFailures:UploadFailure[];
  onUpload:(files:File[])=>Promise<void>;onAttach:(file:File,kind:string)=>Promise<UploadFailure[]>;onRemoveBlock:(blockId:string)=>void;onRemoveFile:(id:string)=>void;
  onRecognize:()=>void;onRetryKinds:()=>void;onChange:(c:FieldChange)=>Promise<void>};

/**
 * The "Документы" tab: files dropped here are uploaded and split into documents right away; a document of a chosen
 * kind is always added together with its file; "Распознать" fills the graphs of the other tabs.
 */
export function DocumentsTab({session,busy:blocked,errors,uploadFailures,onUpload,onAttach,onRemoveBlock,onRemoveFile,onRecognize,onRetryKinds,onChange}:Props) {
  const input=useRef<HTMLInputElement>(null);const [dragging,setDragging]=useState(false);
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
  return <section className="documents-tab" aria-labelledby="documents-heading"><h2 id="documents-heading" className="visually-hidden">Документы</h2>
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
    {errors.length>0&&<div className="notice error" role="alert">{errors.map((e,i)=><p key={i}>{e}</p>)}</div>}
    {notRecognized&&<div className="notice" role="status"><p>Файлов загружено: {session.documents.length}. Виды документов ещё не определены.</p><button type="button" className="secondary" disabled={busy} onClick={onRetryKinds}>Определить виды документов</button></div>}
    <div className="add-document-row">
      <DocumentKindSelector key={selectorKey} label="Добавить документ из справочника" busy={busy} onSelect={setKind}/>
      <button type="button" className="primary" disabled={busy||!kind} onClick={add}>+ Добавить</button>
    </div>
    {hasRows
      ?<DocumentRecords session={session} busy={busy} pending={pending} waiting={waiting} onChange={onChange} onRemove={onRemoveBlock} onRemoveFile={onRemoveFile}
        onAttach={(row,file)=>void attach(row,file)} onDiscard={row=>setPending(rows=>rows.filter(other=>other.key!==row.key))}/>
      :!notRecognized&&<p className="muted documents-empty">Документов пока нет. Загрузите файлы или добавьте документ из справочника.</p>}
    {session.intake?.pending&&session.phase!=='uploading'&&<p className="notice" role="status">Список документов изменён. «Распознать» обработает комплект заново, ваши правки в графах сохранятся.</p>}
    {uploadFailures.map((failure,i)=><p className="upload-file-error field-error" role="alert" key={`${failure.name}-${i}`}><strong>{failure.name}</strong>: {failure.message}</p>)}
    {session.intake?.error&&<div className="notice error" role="alert">Виды документов не определены: {session.intake.error.message}</div>}
    {session.error&&<div className="notice error" role="alert">{session.error.message}</div>}
    {failed.length>0&&<div className="notice warning unrecognized-files" role="alert"><p><strong>Не все документы распознаны.</strong> Не удалось распознать: {failed.join(', ')}. Данные из этих файлов не попадут в графы: загрузите файл заново или заполните графы вручную.</p></div>}
    <div className="tab-footer"><span className="muted">{pending.length>0?'Прикрепите файлы к добавленным документам или удалите эти строки.':''}</span>
      <button type="button" className="primary" disabled={busy||pending.length>0||notRecognized||session.documents.length===0} onClick={()=>{if(failed.length>0&&!window.confirm(UNRECOGNIZED_CONFIRM))return;onRecognize();}}>Распознать</button></div>
  </section>;
}

function DocumentsIcon() {
  return <svg className="document-icon" width="70" height="80" viewBox="0 0 70 80" aria-hidden="true"><rect x="14" y="8" width="44" height="58" fill="#fff" stroke="#c7cfdf" transform="rotate(8 36 37)"/><rect x="10" y="10" width="44" height="58" fill="#fff" stroke="#c7cfdf" transform="rotate(-6 32 39)"/><path d="M14 6h30l12 12v54H14z" fill="#fff" stroke="#555" strokeWidth="1.5"/><path d="M44 6v12h12" fill="none" stroke="#555" strokeWidth="1.5"/><path d="M22 30h26M22 37h26M22 44h26M22 51h18" stroke="#555" strokeWidth="1.5"/></svg>;
}
