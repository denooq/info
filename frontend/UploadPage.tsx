import {useRef,useState} from 'react';
import type {Session,UploadFailure} from './types';
import {recognitionProgress} from './recognition';
const statuses:Record<string,string>={pending:'Готов к распознаванию',recognizing:'Распознаётся',recognized:'Распознан',error:'Ошибка распознавания'};
export const fileSize=(bytes:number)=>bytes>=1048576?`${(bytes/1048576).toFixed(1)} МБ`:`${Math.max(1,Math.round(bytes/1024))} КБ`;
export const ACCEPT='.pdf,.jpg,.jpeg,.png,.xlsx';
type Props={session:Session;busy:boolean;recognizing:boolean;errors:string[];uploadFailures:UploadFailure[];onUpload:(files:File[])=>void;onRemove:(id:string)=>void;onRecognize:()=>void;onDocuments:()=>void};

/** Step 1: one field for every file — separate documents or a single bundle PDF; kinds are found automatically. */
export function UploadPage({session,busy,recognizing,errors,uploadFailures,onUpload,onRemove,onRecognize,onDocuments}:Props) {
  const input=useRef<HTMLInputElement>(null);const [dragging,setDragging]=useState(false);
  const progress=recognitionProgress(session);const processing=progress.active||recognizing;const disabled=busy||processing;
  const processed=['documents','reviewing','calculation','calculated'].includes(session.phase);
  const take=(files:File[])=>{if(files.length&&!disabled)onUpload(files);};
  return <section className="upload-page" aria-labelledby="upload-heading"><div className="hero"><h1 id="upload-heading">Подготовьте декларацию ИМ 40</h1></div>
    <div className={`drop-zone${dragging?' is-dragging':''}`} aria-label="Поле загрузки документов"
      onDragOver={e=>{e.preventDefault();if(!disabled)setDragging(true);}} onDragLeave={()=>setDragging(false)}
      onDrop={e=>{e.preventDefault();setDragging(false);take(Array.from(e.dataTransfer.files));}}>
      <p className="drop-title">Перетащите сюда документы</p>
      <p className="file-hint">Несколько файлов или один PDF со всем комплектом. Вид каждого документа определится автоматически.</p>
      <button type="button" className="primary" disabled={disabled} onClick={()=>input.current?.click()}>Выбрать файлы</button>
      <input className="visually-hidden" ref={input} aria-label="Файлы документов" type="file" multiple accept={ACCEPT} disabled={disabled} onChange={e=>{const files=Array.from(e.currentTarget.files??[]);e.currentTarget.value='';take(files);}}/>
      <p className="file-hint">PDF, JPG, PNG, XLSX · до {fileSize(session.limits.max_file_bytes)} на файл · до {session.limits.max_files} файлов</p>
    </div>
    {errors.length>0&&<div className="notice error" role="alert">{errors.map((e,i)=><p key={i}>{e}</p>)}</div>}
    {(session.documents.length>0||uploadFailures.length>0)&&<div className="file-list">{session.documents.map(document=><div className="file-row" key={document.id}><div><span className="file-name">{document.name}</span><span className="file-meta">{fileSize(document.size)} · {document.pages} стр./лист. · {statuses[document.status]??document.status}</span>{document.error&&<span className="field-error">{document.error.message}</span>}</div><button className="icon-button" disabled={disabled} aria-label={`Удалить ${document.name}`} onClick={()=>onRemove(document.id)}>×</button></div>)}
      {uploadFailures.map((failure,i)=><p className="upload-file-error field-error" role="alert" key={`${failure.name}-${i}`}><strong>{failure.name}</strong>: {failure.message}</p>)}</div>}
    {session.documents.length>0&&<div className="upload-actions"><span className="muted">Файлов: {session.documents.length}</span>{processed
      ?<button type="button" className="primary" disabled={disabled} onClick={onDocuments}>К документам</button>
      :<button type="button" className="primary" disabled={disabled} onClick={onRecognize}>{processing?'Распознавание…':'Распознать документы'}</button>}</div>}
    {processing&&<div className="notice progress" role="status" aria-live="polite"><span className="spinner"/><div><div>Распознано файлов: {progress.recognized} из {progress.total}.{progress.failed>0&&` Ошибок: ${progress.failed}.`}</div>{progress.mapping&&<div>Заполняем графы декларации и определяем виды документов…</div>}</div></div>}
    {session.error&&<div className="notice error" role="alert">{session.error.message}</div>}
  </section>;
}
