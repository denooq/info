import type { Session } from './types';
import type { Calculation } from './CalculationPage';

type Props={session:Session;onBack:()=>void};

/** Printed declaration (project): built by the server from the confirmed graph texts and the current calculation. */
export function DeclarationPage({session,onBack}:Props) {
  const calc=session.calculation as Calculation|null;
  const current=!!calc&&calc.dataRevision===session.dataRevision&&calc.consistent;
  const url=current?`/api/print/declaration?v=${session.dataRevision}-${calc.hash.slice(0,12)}`:null;
  return <div className="declaration-page"><div className="page-intro"><h1>Декларация</h1><p>Печатная форма ДТ по данным проверки и текущему расчёту. Это проект: XML и отправка не формируются.</p></div>
    {url?<>
      <div className="declaration-actions"><a className="button primary" href={url} download="declaration-project.pdf">Скачать PDF</a><a className="text-button" href={url} target="_blank" rel="noopener">Открыть в новой вкладке</a></div>
      <iframe className="declaration-preview" title="Печатная форма декларации" src={url}/>
    </>:<div className="notice error" role="alert"><p>Пересчитайте текущие данные: расчёт отсутствует или устарел.</p><button className="secondary" onClick={onBack}>Перейти к расчёту</button></div>}
    <div className="review-footer"><button className="secondary" onClick={onBack}>К расчёту</button></div>
  </div>;
}
