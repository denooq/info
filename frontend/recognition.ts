import type {Session} from './types';

// Identity includes the session and selected types, not transient job progress.
export function recognitionKey(session:Session):string {
  return JSON.stringify([session.csrfToken,session.createdAt,session.documents.map(d=>[d.id,d.documentKind??null,d.classifierVersion??null]).sort((a,b)=>String(a[0]).localeCompare(String(b[0])))]);
}

export function recognitionProgress(session:Session) {
  const activeJobs=session.jobs.filter(j=>['ocr','mapping'].includes(j.kind)&&['queued','running'].includes(j.status));
  const activeFiles=new Set(activeJobs.filter(j=>j.kind==='ocr').map(j=>j.documentId));
  const total=session.documents.length;
  const recognized=session.documents.filter(d=>d.status==='recognized'&&!activeFiles.has(d.id)).length;
  const failed=session.documents.filter(d=>d.status==='error'&&!activeFiles.has(d.id)).length;
  return {active:session.phase==='recognizing',total,recognized,failed,mapping:total>0&&recognized+failed===total,terminal:session.phase==='documents'&&activeJobs.length===0};
}

export const MAPPING_STAGE='Документы распознаны. Определяем виды и заполняем графы с помощью ИИ — обычно 2–5 минут';

/** 47000 -> "47 с", 107000 -> "1 мин 47 с". */
export function formatElapsed(ms:number):string {
  const seconds=Math.max(0,Math.floor(ms/1000));
  return seconds<60?`${seconds} с`:`${Math.floor(seconds/60)} мин ${seconds%60} с`;
}

/** Second line of the recognition preloader: the file counter while files are read, then the AI stage. */
export function recognitionDetails(session:Session):string|undefined {
  const progress=recognitionProgress(session);if(progress.total===0)return undefined;
  if(progress.mapping)return progress.failed>0?`${MAPPING_STAGE} · ошибок распознавания: ${progress.failed}`:MAPPING_STAGE;
  return `Распознано файлов: ${progress.recognized} из ${progress.total}${progress.failed>0?` · ошибок: ${progress.failed}`:''}`;
}

/** "ИИ не ответил, повторяем запрос (попытка 2) через 15 с" while a recognition job waits for or runs a retry. */
export function retryNote(session:Session,nowMs:number):string|undefined {
  const job=session.jobs.find(j=>['ocr','mapping'].includes(j.kind)&&['queued','running'].includes(j.status)&&!!j.error&&(j.attempts??0)>=1);
  if(!job)return undefined;
  const attempt=job.status==='queued'?(job.attempts??0)+1:(job.attempts??0);
  const wait=job.status==='queued'&&job.nextAttemptAt?Math.ceil(job.nextAttemptAt-nowMs/1000):0;
  return `ИИ не ответил, повторяем запрос (попытка ${attempt})${wait>0?` через ${wait} с`:''}`;
}

/** Uploaded files whose recognition failed: their numbers and graphs stay empty. */
export function failedFiles(session:Session):string[]{
  return session.documents.filter(d=>d.status==='error').map(d=>d.name);
}
export const UNRECOGNIZED_CONFIRM={title:'Не все документы распознаны',body:'Данные из нераспознанных файлов не попадут в графы. Продолжить?',confirm:'Продолжить'};
