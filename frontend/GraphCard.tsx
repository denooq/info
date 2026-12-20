import type {ReactNode} from 'react';
import type {Graph} from './types';

function sentenceCase(value:string):string {
  const lowered=value.toLocaleLowerCase('ru-RU');
  return lowered.replace(/^\p{L}/u,letter=>letter.toLocaleUpperCase('ru-RU'));
}

export const graphNumber=(id:string)=>id==='B'?'В':id.replace('a','а');

/**
 * One graph as a row: a fixed-width label on the left ("Графа N" and the title) and the editor across the rest.
 * Goods graphs of the second and later goods get an id suffix so that `#graph-N` still points to the first goods.
 */
export function GraphCard({graph,suffix='',number,note,warning=false,children}:{graph:Graph;suffix?:string;number?:string;note?:string;warning?:boolean;children:ReactNode}) {
  return <section id={`graph-${graph.id}${suffix}`} data-graph-id={graph.id} className={`graph-row${warning?' has-conflict':''}`} tabIndex={-1} aria-labelledby={`graph-title-${graph.id}${suffix}`}>
    <div className="graph-label"><span className="graph-number">Графа {number??graphNumber(graph.id)}</span><h3 id={`graph-title-${graph.id}${suffix}`}>{sentenceCase(graph.title)}</h3>{note&&<span className="graph-note">{note}</span>}</div>
    <div className="graph-value">{children}</div>
  </section>;
}
