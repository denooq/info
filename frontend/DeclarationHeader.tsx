import {SearchSelect} from './Controls';
import {useConfirm} from './Modal';
import {domId} from './FieldRow';
import {Notification,focusElement} from './Notification';
import type {FieldChange,Registry,Session} from './types';

/**
 * Graph 7 (prod DT-07, section 8) on the «Вопросы» tab: «Есть особенность декларирования?» Да / Нет; with «Да» the code of
 * the RK features for procedure 40 appears. Graph 1 is not shown: the MVP declares IM 40 ЭД only.
 */
export function DeclarationFeature({session,registry,busy,onChange}:{session:Session;registry:Registry;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const d=session.draft.declaration;const [modal,confirm]=useConfirm();
  const features=(registry.catalogs.lists.features??[]).map(entry=>({value:entry.code,label:`${entry.code} · ${entry.label}`}));
  const applicable=d.referenceApplicable===true;const feature=typeof d.referenceNumber==='string'?d.referenceNumber:'';
  const errors=session.validation.errors.filter(error=>['1','7'].includes(error.graphId??''));
  const save=(key:string,value:string|boolean|null)=>onChange({fieldId:`declaration.${key}`,entityId:null,value});
  const featureId=domId('declaration/_/referenceNumber');
  // «Нет» on a filled code asks first (design system, Modal): the code of graph 7 is excluded.
  async function toggle(next:boolean){
    if(!next&&feature!==''&&!await confirm({title:'Исключить данные?',body:<p>Будут исключены: Графа 7 · особенность {feature}</p>,confirm:'Исключить',danger:true}))return;
    await save('referenceApplicable',next);
  }
  return <div className="field-row question-field" data-graph="7">{modal}
    <label className="field-label" htmlFor="header-feature-applicable">Есть особенность декларирования?<span className="field-location">ДТ 7</span></label>
    <div className="field-control"><div className="field-input">
      <select id="header-feature-applicable" value={applicable?'yes':'no'} disabled={busy} onChange={event=>void toggle(event.target.value==='yes')}><option value="no">Нет</option><option value="yes">Да</option></select>
    </div>
    {applicable&&<div className="field-input feature-code"><span className="visually-hidden"><label htmlFor={featureId}>Код особенности декларирования</label></span>
      <SearchSelect id={featureId} value={feature} options={features} disabled={busy} invalid={errors.some(error=>error.graphId==='7')} placeholder="Выберите особенность" onSelect={value=>void save('referenceNumber',value||null)}/></div>}
    {errors.map(error=><Notification key={`${error.address}|${error.code}`} kind={error.severity==='warning'?'warning':'error'} id={`header|${error.code}|${error.message}`} code={error.rule??error.code} onOpen={()=>focusElement(error.graphId==='7'?featureId:'header-feature-applicable')}>{error.message}</Notification>)}
    </div>
  </div>;
}
