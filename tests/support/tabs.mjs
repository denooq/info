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

/** Answer of one question (UI-12 select) by its visible label, on «Вопросы» or in graph 39. */
export async function answer(page,key,label){await page.locator(`[data-question="${key}"] select`).selectOption({label});}

/** «Вопросы» after recognition: answers every open question with «Нет» (or its first answer) and goes on to «Участники». */
export async function answerQuestions(page){
  await page.locator('.review-page[data-tab="questions"]').waitFor();
  const open=page.locator('.questions-page .question-field.is-waiting');
  for(let left=await open.count();left>0;left--){const select=open.first().locator('select');const labels=await select.locator('option').allTextContents();
    await select.selectOption({label:labels.find(l=>/^(нет|без контейнера)$/i.test(l))??labels.find(Boolean)});await expect(open).toHaveCount(left-1);}
  await page.getByRole('button',{name:'Далее: Участники →',exact:true}).click();await page.locator('.review-page[data-tab="parties"]').waitFor();
}
