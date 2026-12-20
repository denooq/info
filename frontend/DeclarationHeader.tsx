import {SearchSelect} from './Controls';
import {useConfirm} from './Modal';
import {domId} from './FieldRow';
import {Notification,focusElement} from './Notification';
import type {FieldChange,Registry,Session} from './types';

const NONE='none';

/**
 * Graph 7 (prod DT-07, section 8) on the «Опросник» tab: one list «Особенность декларирования» — «Нет» or a code of the RK
 * features for procedure 40. Graph 1 is not shown: the MVP declares IM 40 ЭД only.
 */
export function DeclarationFeature({session,registry,busy,onChange}:{session:Session;registry:Registry;busy:boolean;onChange:(c:FieldChange)=>Promise<void>}) {
  const d=session.draft.declaration;const [modal,confirm]=useConfirm();
  const options=[{value:NONE,label:'Нет'},...(registry.catalogs.lists.features??[]).map(entry=>({value:entry.code,label:`${entry.code} · ${entry.label}`}))];
  const applicable=d.referenceApplicable===true;const feature=typeof d.referenceNumber==='string'?d.referenceNumber:'';
  const errors=session.validation.errors.filter(error=>['1','7'].includes(error.graphId??''));
  const save=(key:string,value:string|boolean|null)=>onChange({fieldId:`declaration.${key}`,entityId:null,value});
  const id=domId('declaration/_/referenceNumber');
  async function choose(value:string){
    if(value===NONE||value===''){
      if(!applicable)return;
      // «Нет» on a filled code asks first (design system, Modal): the code of graph 7 is excluded.
      if(feature!==''&&!await confirm({title:'Исключить данные?',body:<p>Будут исключены: Графа 7 · особенность {feature}</p>,confirm:'Исключить',danger:true}))return;
      await save('referenceApplicable',false);return;
    }
    if(!applicable)await save('referenceApplicable',true);
    await save('referenceNumber',value);
  }
  return <div className="field-row question-field" data-graph="7">{modal}
    <label className="field-label" htmlFor={id}>Особенность декларирования<span className="field-location">ДТ 7</span></label>
    <div className="field-control"><div className="field-input">
      <SearchSelect key={applicable?feature:NONE} id={id} value={applicable?feature:NONE} options={options} disabled={busy} invalid={errors.some(error=>error.graphId==='7')} placeholder="Выберите особенность" onSelect={value=>void choose(value)}/>
    </div>
    {errors.map(error=><Notification key={`${error.address}|${error.code}`} kind={error.severity==='warning'?'warning':'error'} id={`header|${error.code}|${error.message}`} code={error.rule??error.code} onOpen={()=>focusElement(id)}>{error.message}</Notification>)}
    </div>
  </div>;
}
