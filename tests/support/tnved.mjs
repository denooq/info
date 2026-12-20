import {expect} from '@playwright/test';

/** Graph 33 (UI-11): the value field of the goods item (code — name). */
export const tnvedValue=(page,goodsId)=>page.locator(`[data-address="goods/${goodsId}/commodityCode"] input.graph-readonly`);

/** Graph 33 (UI-11): open the pencil and choose a code through the catalogue search under the candidates table. */
export async function chooseTnved(page,goodsId,code){
  const graph=page.locator(`[data-address="goods/${goodsId}/commodityCode"]`);
  const pencil=graph.getByRole('button',{name:'Изменить графу 33'});
  if(await pencil.getAttribute('aria-expanded')!=='true')await pencil.click();
  const search=page.locator(`#tnved-search-${goodsId}`);await search.fill(code);
  await graph.getByRole('button',{name:'Найти'}).click();
  await graph.locator('.tnved-result',{hasText:code}).first().click();
  await expect(tnvedValue(page,goodsId)).toHaveValue(new RegExp(`^${code}`));
}
