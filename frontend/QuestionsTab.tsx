import React,{useEffect,useState} from 'react';
import {SourceButton,type SourceRow} from './Controls';
import {Notification} from './Notification';
import {useConfirm} from './Modal';
import {sourceLinks} from './sourceFiles';
import type {FieldChange,Question,Registry,Session} from './types';
import {DeclarationFeature} from './DeclarationHeader';
import type {Tab} from './tabs';

const SOURCE_CAPTIONS:Record<NonNullable<Question['source']>,string>={document:'Из документов',user:'Введено вручную',default:'По умолчанию'};

/** DOM id of a question: notifications of FACT_REQUIRED (address «fact/<key>») lead here. */
export const questionId=(key:string)=>`question-${key.replace(/[^a-zA-Z0-9-]/g,'-')}`;

/** Asks before an answer that excludes filled graphs (design system, Modal); `false` keeps the old answer. */
export function useFactAnswer(onAnswer:(key:string,value:string,exclude:boolean)=>Promise<void>) {
  const [modal,confirm]=useConfirm();
  async function answer(question:Question,value:string) {
    if(value===question.value)return;
    const excluded=question.excludes[value]??[];
    if(excluded.length>0&&!await confirm({title:'Изменить ответ?',body:<><p>Данные этих граф будут исключены:</p><ul>{excluded.map(graph=><li key={graph}>{graph}</li>)}</ul></>,confirm:'Изменить ответ',danger:true}))return;
    await onAnswer(question.key,value,excluded.length>0);
  }
  return [modal,answer] as const;
}

/**
 * «Опросник» tab (prod DT-Facts, section 7; UI-12): the declaration facts the documents do not contain, asked once.
 * Blocks «По декларации» and «Таможенная стоимость (ДТС)», questions in two columns as fields with a select.
 * The goods questions (quota) are answered in graph 39 on «Товары».
 */
export function QuestionsTab({session,registry,busy,onAnswer,onChange,onTab}:{session:Session;registry:Registry;busy:boolean;onAnswer:(key:string,value:string,exclude:boolean)=>Promise<void>;onChange:(c:FieldChange)=>Promise<void>;onTab:(tab:Tab)=>void}) {
  const questions=session.questions??[];const [modal,answer]=useFactAnswer(onAnswer);const [error,setError]=useState('');
  const open=session.access?.graphs==='open';
  const declaration=questions.filter(q=>q.group==='declaration');const dts=questions.filter(q=>q.group==='dts');
  const waiting=[...declaration,...dts].filter(q=>q.available&&q.value===null).length;
  const field=(question:Question)=><QuestionField key={question.key} question={question} session={session} busy={busy} onAnswer={value=>answer(question,value).catch(cause=>setError((cause as Error).message))}/>;
  return <div className="review-page questions-page" data-tab="questions">{modal}
    <h2 className="visually-hidden">Опросник</h2>
    <p className="questions-intro muted">Ответьте на вопросы, которых нет в документах. Найденные в документах ответы можно изменить.</p>
    {error&&<Notification kind="error" id={`facts|${error}`}>{error}</Notification>}
    <section className="graph-block" aria-label="По декларации"><div className="graph-block-head"><h2>По декларации</h2></div><div className="fields-grid questions-grid"><DeclarationFeature session={session} registry={registry} busy={busy} onChange={onChange}/>{declaration.map(field)}</div></section>
    {dts.length>0&&<section className="graph-block" aria-label="Таможенная стоимость (ДТС)" id="section-dts"><div className="graph-block-head"><h2>Таможенная стоимость (ДТС)</h2></div><div className="fields-grid questions-grid">{dts.map(field)}</div></section>}
    <div className="review-footer"><div>{waiting>0?<strong>Вопросов без ответа: {waiting}</strong>:<span className="muted">На все вопросы есть ответ.</span>}</div>
      <div className="review-footer-actions"><button type="button" className="secondary" onClick={()=>onTab('documents')}>← Документы</button><button type="button" className="primary" disabled={!open} onClick={()=>onTab('parties')}>Далее: Участники →</button></div></div>
  </div>;
}

/**
 * One question as a form field (UI-12): the question on the left, a select with the answers on the right,
 * under it the source of the answer and the graphs that read it.
 */
export function QuestionField({question,session,busy,onAnswer,label}:{question:Question;session:Session;busy:boolean;onAnswer:(value:string)=>Promise<void>;label?:string}) {
  const id=questionId(question.key);
  // The chosen answer shows at once; the server answer replaces it (a cancelled Modal or an error brings the old one back).
  const [chosen,setChosen]=useState<string|null>(null);useEffect(()=>setChosen(null),[question.value]);
  const shown=chosen??question.value??'';
  const files=question.source==='document'?sourceLinks(question.evidenceIds,session.evidence):[];
  const rows:SourceRow[]=files.length>0?[{key:'document',document:files.map(file=>file.label).join(', '),files,value:question.options.find(o=>o.value===question.value)?.label??'',current:true}]:[];
  const graphs=question.graphs.includes('ДТС')?`ДТС ${question.number??''}`.trim():`ДТ ${question.graphs.join(', ')}`;
  // A question opened by «Да» to another one is hidden until that answer (as the fields of graphs 19, 31, 39, 48).
  if(!question.available)return null;
  const waiting=question.value===null&&question.available;
  return <div className={`field-row question-field${waiting?' is-waiting':''}${question.available?'':' is-unavailable'}`} data-question={question.key} title={question.available?undefined:'Доступно при ответе «Да» на вопрос 7а'}>
    <label className="field-label" htmlFor={id}>{label??question.question}{question.available&&<span className="required" aria-label="обязательное поле"> *</span>}<span className="field-location">{graphs}</span></label>
    <div className="field-control"><div className="field-input">
      <select id={id} value={shown} disabled={busy||!question.available} aria-invalid={waiting||undefined} onChange={event=>{const value=event.target.value;if(!value)return;setChosen(value);void onAnswer(value).finally(()=>setChosen(null));}}>
        {question.value===null&&<option value="">Выберите ответ</option>}
        {question.options.map(option=><option key={option.value} value={option.value}>{option.label.charAt(0).toUpperCase()+option.label.slice(1)}</option>)}
      </select>
      {rows.length>0&&<SourceButton rows={rows} label={`Источник ответа: ${question.question}`}/>}
    </div><div className="field-meta">{question.source&&question.value!==null&&<span className="value-status">{SOURCE_CAPTIONS[question.source]}</span>}</div></div>
  </div>;
}

/** In a dependent graph: the answer and a link to the question instead of the graph's own switch (DT-Facts, section 7). */
export function FactAnswer({session,factKey,label,onOpen}:{session:Session;factKey:string;label?:string;onOpen:(key:string)=>void}) {
  const question=session.questions?.find(q=>q.key===factKey);if(!question)return null;
  const answer=question.options.find(option=>option.value===question.value)?.label;
  return <p className="fact-answer">{label??question.question} <b>{answer??'нет ответа'}</b>{question.source&&answer&&<span className="muted"> · {SOURCE_CAPTIONS[question.source]}</span>} <button type="button" className="text-button" onClick={()=>onOpen(factKey)}>Изменить на вкладке «Опросник»</button></p>;
}
