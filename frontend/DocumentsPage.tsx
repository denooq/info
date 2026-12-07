import {useRef,useState} from 'react';
import {DocumentKindSelector,type DocumentKind} from './DocumentKindSelector';
import {DocumentRecords} from './DocumentRecords';
import {ACCEPT} from './UploadPage';
import {recognitionProgress} from './recognition';
import type {FieldChange,Session,UploadFailure} from './types';

type Props={session:Session;busy:boolean;recognizing:boolean;errors:string[];uploadFailures:UploadFailure[];onChange:(c:FieldChange)=>Promise<void>;onRemoveBlock:(blockId:string)=>void;onAttach:(file:File,kind:string)=>void;onNext:()=>void;onBack:()=>void};

/**
 * Step 2 = graph 44: documents found in the uploaded files (code, kind name, number, date). Number and date are edited
 * in place; a document is deleted or attached with a kind chosen from the classifier. "Далее" processes the set again
 * when documents were added or deleted, otherwise it opens the review.
 */
export function DocumentsPage({session,busy,recognizing,errors,uploadFailures,onChange,onRemoveBlock,onAttach,onNext,onBack}:Props) {
  const input=useRef<HTMLInputElement>(null);const [kind,setKind]=useState<DocumentKind|null>(null);
  const progress=recognitionProgress(session);const processing=progress.active||recognizing;const disabled=busy||processing;
  const pending=session.intake?.pending??false;
  // Choosing a kind opens the file picker in the same click: a document is added only together with its file.
  function choose(selected:DocumentKind){setKind(selected);input.current?.click();return Promise.resolve();}
  return <section className="documents-page" aria-labelledby="documents-heading">
    <div className="hero"><h1 id="documents-heading">Документы (графа 44)</h1><p className="muted">Проверьте найденные документы, их номера и даты. Документы с неопределённым видом не показаны: добавьте недостающие из справочника.</p></div>
    {errors.length>0&&<div className="notice error" role="alert">{errors.map((e,i)=><p key={i}>{e}</p>)}</div>}
    <DocumentRecords session={session} busy={disabled} onChange={onChange} onRemove={onRemoveBlock}/>
    <div className="add-document">
      <DocumentKindSelector label="Добавить документ" actionLabel="Приложить файл" busy={disabled} onAdd={choose}/>
      <input className="visually-hidden" ref={input} aria-label="Файл добавляемого документа" type="file" accept={ACCEPT} disabled={disabled} onChange={e=>{const file=e.currentTarget.files?.[0];e.currentTarget.value='';if(file&&kind)onAttach(file,kind.code);setKind(null);}}/>
      {uploadFailures.map((failure,i)=><p className="upload-file-error field-error" role="alert" key={`${failure.name}-${i}`}><strong>{failure.name}</strong>: {failure.message}</p>)}
    </div>
    {pending&&!processing&&<p className="notice" role="status">Список документов изменён. «Далее» обработает комплект заново.</p>}
    {processing&&<div className="notice progress" role="status" aria-live="polite"><span className="spinner"/><div><div>Распознано файлов: {progress.recognized} из {progress.total}.{progress.failed>0&&` Ошибок: ${progress.failed}.`}</div>{progress.mapping&&<div>Обрабатываем документы и заполняем графы…</div>}</div></div>}
    {session.intake?.error&&<div className="notice error" role="alert">Виды документов не определены: {session.intake.error.message}</div>}
    {session.error&&<div className="notice error" role="alert">{session.error.message}</div>}
    <div className="upload-actions"><button type="button" className="secondary" disabled={disabled} onClick={onBack}>Назад</button><button type="button" className="primary" disabled={disabled} onClick={onNext}>{processing?'Обработка…':'Далее'}</button></div>
  </section>;
}
