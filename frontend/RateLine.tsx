import type {Session} from './types';
import {rateLine,rateText} from './rates';

/** «Курсы валют» block of the calculation page: read-only; rates are entered in graph 23 on the review page. */
export function RateLine({session}:{session:Session}) {
  const {items}=rateLine(session.draft,session.draft.fieldStates);
  return <section className="form-section info-block" id="section-rate" aria-labelledby="rates-heading"><h2 id="rates-heading">Курсы валют</h2>
    <ul className="info-list">{items.map(item=><li key={item.currency}>{rateText(item)}</li>)}</ul>
  </section>;
}
