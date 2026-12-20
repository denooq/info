import {expect} from '@playwright/test';
/** DT40 tabs in browser tests: graphs live on their own tab, "К расчёту" is on the last data tab. */
/** Errors and warnings stay over the page until closed (design system, Notification); tests close them before a tab click. */
export async function closeNotifications(page){const close=page.locator('#notifications').getByRole('button',{name:'Закрыть сообщение'});while(await close.count())await close.first().click();}

export async function openTab(page,id){await closeNotifications(page);await page.locator(`#tab-${id}`).click();await page.locator(`.review-page[data-tab="${id}"]`).waitFor();}

/** Opens the "Стоимость и платежи" tab where the footer holds the "К расчёту" button. */
export async function calculateButton(page){await openTab(page,'costs');return page.getByRole('button',{name:'К расчёту',exact:true});}

export async function toCalculation(page){await (await calculateButton(page)).click();}

/** Opens a source panel of a field and picks the document value shown in the given text. */
export async function pickSource(row,value){await row.getByRole('button',{name:'Источники значения'}).click();const panel=row.page().getByRole('dialog',{name:'Источники значения'});await panel.getByRole('row').filter({hasText:value}).getByRole('button',{name:'Изменить'}).click();}

/** Answer of one question (UI-12 select) by its visible label, on «Опросник» or in graph 39. */
export async function answer(page,key,label){await page.locator(`[data-question="${key}"] select`).selectOption({label});}

/** «Опросник» after recognition: answers every open question with «Нет» (or its first answer) and goes on to «Участники». */
export async function answerQuestions(page){
  await page.locator('.review-page[data-tab="questions"]').waitFor();
  const open=page.locator('.questions-page .question-field.is-waiting');
  for(let left=await open.count();left>0;left--){const select=open.first().locator('select');const labels=await select.locator('option').allTextContents();
    await select.selectOption({label:labels.find(l=>/^(нет|без контейнера)$/i.test(l))??labels.find(Boolean)});await expect(open).toHaveCount(left-1);}
  await page.getByRole('button',{name:'Далее: Участники →',exact:true}).click();await page.locator('.review-page[data-tab="parties"]').waitFor();
}

/** Graphs 35/38 are one card of requisites (UI-04): opens its pencil for the goods item and returns the card. */
export async function massCard(page,goodsIndex=1){const card=page.locator(goodsIndex===1?'#graph-35':`#graph-35-goods-${goodsIndex}`);const pencil=card.getByRole('button',{name:'Изменить графу 35'});if(await pencil.isEnabled())await pencil.click();await card.locator('.graph-editor-panel').waitFor();return card;}

/** Saves the open 35/38 card; the edits are sent together. */
export async function saveMass(card){await card.getByRole('button',{name:'Сохранить',exact:true}).click();await card.locator('.graph-editor-panel').waitFor({state:'detached'});}
