import React,{useEffect,useState} from 'react';
import {SourceButton,type SourceRow} from './Controls';
import {Notification} from './Notification';
import {useConfirm} from './Modal';
import {sourceLinks} from './sourceFiles';
import type {Question,Session} from './types';
import type {Tab} from './tabs';

const SOURCE_CAPTIONS:Record<NonNullable<Question['source']>,string>={document:'Из документов',user:'Введено вручную',default:'По умолчанию'};

/** DOM id of a question: notifications of FACT_REQUIRED (address «fact/<key>») lead here. */
export const questionId=(key:string)=>`question-${key.replace(/[^a-zA-Z0-9-]/g,'-')}`;

/**
 * «Вопросы» tab (prod DT-Facts, section 7; UI-12): the facts the documents do not contain, asked once.
 * Groups «По декларации», one per goods item and «Таможенная стоимость (ДТС)»; on the right the graphs that read the answer.
 */
export function QuestionsTab({session,busy,onAnswer,onTab}:{session:Session;busy:boolean;onAnswer:(key:string,value:string,exclude:boolean)=>Promise<void>;onTab:(tab:Tab)=>void}) {
  const questions=session.questions??[];const [modal,confirm]=useConfirm();const [error,setError]=useState('');
  const open=session.access?.graphs==='open';const waiting=questions.filter(q=>q.available&&q.value===null).length;
  async function answer(question:Question,value:string) {
    if(value===question.value)return;setError('');
    const excluded=question.excludes[value]??[];
    // An answer that excludes filled graphs asks first (design system, Modal): «Отмена» keeps the answer.
    if(excluded.length>0&&!await confirm({title:'Изменить ответ?',body:<><p>Данные этих граф будут исключены:</p><ul>{excluded.map(graph=><li key={graph}>{graph}</li>)}</ul></>,confirm:'Изменить ответ',danger:true}))return;
    try{await onAnswer(question.key,value,excluded.length>0);}catch(cause){setError((cause as Error).message);}
  }
  const item=(question:Question)=><QuestionRow key={question.key} question={question} session={session} busy={busy} onAnswer={value=>answer(question,value)}/>;
  const declaration=questions.filter(q=>q.group==='declaration');const dts=questions.filter(q=>q.group==='dts');
  return <div className="review-page questions-page" data-tab="questions">{modal}
    <h2 className="visually-hidden">Вопросы</h2>
    <p className="questions-intro muted">Ответьте на вопросы, которых нет в документах. Найденные в документах ответы можно изменить.</p>
    {error&&<Notification kind="error" id={`facts|${error}`}>{error}</Notification>}
    {declaration.length>0&&<section className="graph-block" aria-label="По декларации"><div className="graph-block-head"><h2>По декларации</h2></div>{declaration.map(item)}</section>}
    {session.draft.goods.map((goods,index)=>{const own=questions.filter(q=>q.group==='goods'&&q.goodsId===goods.id);if(own.length===0)return null;
      return <section className="graph-block questions-goods" key={goods.id} aria-label={`Товар ${index+1}`}>
        <header className="goods-head"><b>Товар {index+1}</b><span className="goods-head-description">{String(goods.description??'Без описания')}</span><span className="goods-head-code">{goods.commodityCode?String(goods.commodityCode):''}</span></header>
        {own.map(item)}
      </section>;})}
    {dts.length>0&&<section className="graph-block" aria-label="Таможенная стоимость (ДТС)" id="section-dts"><div className="graph-block-head"><h2>Таможенная стоимость (ДТС)</h2></div>{dts.map(item)}</section>}
    <div className="review-footer"><div>{waiting>0?<strong>Вопросов без ответа: {waiting}</strong>:<span className="muted">На все вопросы есть ответ.</span>}</div>
      <div className="review-footer-actions"><button type="button" className="secondary" onClick={()=>onTab('documents')}>← Документы</button><button type="button" className="primary" disabled={!open} onClick={()=>onTab('parties')}>Далее: Участники →</button></div></div>
  </div>;
}

/** One question (UI-12): text, answers as radio buttons, the dependent graphs on the right, the source of the answer. */
function QuestionRow({question,session,busy,onAnswer}:{question:Question;session:Session;busy:boolean;onAnswer:(value:string)=>Promise<void>}) {
  const name=questionId(question.key);
  // The chosen answer shows at once; the server answer replaces it (a cancelled Modal or an error brings the old one back).
  const [chosen,setChosen]=useState<string|null>(null);useEffect(()=>setChosen(null),[question.value]);
  const shown=chosen??question.value;const disabled=busy||!question.available;
  const files=question.source==='document'?sourceLinks(question.evidenceIds,session.evidence):[];
  const rows:SourceRow[]=files.length>0?[{key:'document',document:files.map(file=>file.label).join(', '),files,value:question.options.find(o=>o.value===question.value)?.label??'',current:true}]:[];
  const graphs=question.graphs.includes('ДТС')?'ДТС':`${question.graphs.length>1?'графы':'графа'} ${question.graphs.join(', ')}`;
  return <fieldset className={`question-row${question.value===null&&question.available?' is-waiting':''}${question.available?'':' is-unavailable'}`} id={name} tabIndex={-1} disabled={disabled} aria-disabled={!question.available||undefined} title={question.available?undefined:'Доступно при ответе «Да» на вопрос 7а'} data-question={question.key}>
    <legend className="question-text">{question.number&&<b className="question-number">ДТС {question.number} </b>}{question.question}</legend>
    <span className="question-graphs muted">{graphs}</span>
    <div className="question-options" role="radiogroup" aria-label={question.question}>
      {question.options.map(option=><label key={option.value} className="question-option"><input type="radio" name={name} value={option.value} checked={shown===option.value} onChange={()=>{setChosen(option.value);void onAnswer(option.value).finally(()=>setChosen(null));}}/>{option.label}</label>)}
      {rows.length>0&&<SourceButton rows={rows} label={`Источник ответа: ${question.question}`}/>}
      {question.source&&question.value!==null&&<span className="value-status">{SOURCE_CAPTIONS[question.source]}</span>}
    </div>
  </fieldset>;
}

/** In a dependent graph: the answer and a link to the question instead of the graph's own switch (DT-Facts, section 7). */
export function FactAnswer({session,factKey,label,onOpen}:{session:Session;factKey:string;label?:string;onOpen:(key:string)=>void}) {
  const question=session.questions?.find(q=>q.key===factKey);if(!question)return null;
  const answer=question.options.find(option=>option.value===question.value)?.label;
  return <p className="fact-answer">{label??question.question} <b>{answer??'нет ответа'}</b>{question.source&&answer&&<span className="muted"> · {SOURCE_CAPTIONS[question.source]}</span>} <button type="button" className="text-button" onClick={()=>onOpen(factKey)}>Изменить на вкладке «Вопросы»</button></p>;
}
