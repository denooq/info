import {ConditionalBlock} from './ConditionalBlock';
import {SearchSelect} from './Controls';
import {domId} from './FieldRow';
import {Notification,focusElement} from './Notification';
import type {FieldChange,Registry,Session} from './types';

const PROCEDURE='40';

/**
 * Page header of the declaration (prod DT-01, DT-07, section 8): one line under the title.
 * Graph 1 — the procedure from the catalog (UI-02); the MVP declares IM 40 only, the other procedures are listed grey.
 * Graph 7 — the declaration feature as a conditional block (UI-05): a tick, then the code of the RK features for procedure 40.
 */
export function DeclarationHeader({session,registry,busy,onChange}:{session:Session;registry:Registry;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const d=session.draft.declaration;const lists=registry.catalogs.lists;
  const procedures=lists.procedures??[];const features=(lists.features??[]).map(entry=>({value:entry.code,label:`${entry.code} · ${entry.label}`}));
  const applicable=d.referenceApplicable===true;const feature=typeof d.referenceNumber==='string'?d.referenceNumber:'';
  const errors=session.validation.errors.filter(error=>['1','7'].includes(error.graphId??''));
  const save=(key:string,value:string|boolean|null)=>onChange({fieldId:`declaration.${key}`,entityId:null,value});
  const featureId=domId('declaration/_/referenceNumber');
  return <section className="declaration-header" aria-label="Шапка декларации">
    <div className="header-graph" data-graph="1">
      <label className="header-graph-label" htmlFor="header-procedure">Графа 1</label>
      <select id="header-procedure" value={PROCEDURE} disabled={busy} onChange={()=>undefined} aria-describedby="header-procedure-hint">
        <option value={PROCEDURE}>{`${String(d.kind??'ИМ')} ${PROCEDURE} ${String(d.format??'ЭД')}`}</option>
        {procedures.filter(entry=>entry.code!==PROCEDURE).map(entry=><option key={entry.code} value={entry.code} disabled>{`${entry.code} · ${entry.label} — в работе`}</option>)}
      </select>
      <span id="header-procedure-hint" className="visually-hidden">Другие процедуры в работе</span>
    </div>
    <div className="header-graph" data-graph="7">
      <span className="header-graph-label">Графа 7</span>
      <ConditionalBlock id="header-feature-applicable" label="Особенность декларирования" checked={applicable} filled={feature!==''} disabled={busy}
        condition="Отметьте «Особенность декларирования», если она применяется" excluded={`Графа 7 · особенность ${feature}`} onToggle={checked=>save('referenceApplicable',checked)}>
        <span className="visually-hidden"><label htmlFor={featureId}>Код особенности декларирования</label></span>
        <SearchSelect id={featureId} value={feature} options={features} disabled={!applicable||busy} invalid={errors.some(error=>error.graphId==='7')} placeholder="Выберите особенность" onSelect={value=>void save('referenceNumber',value||null)}/>
      </ConditionalBlock>
    </div>
    {errors.map(error=><Notification key={`${error.address}|${error.code}`} kind={error.severity==='warning'?'warning':'error'} id={`header|${error.code}|${error.message}`} code={error.rule??error.code} onOpen={()=>focusElement(error.graphId==='7'?featureId:'header-procedure')}>{error.message}</Notification>)}
  </section>;
}
