/** DT40 tabs in browser tests: graphs live on their own tab, "К расчёту" is on the last data tab. */
export async function openTab(page,id){await page.locator(`#tab-${id}`).click();await page.locator(`.review-page[data-tab="${id}"]`).waitFor();}

/** Opens the "Стоимость и платежи" tab where the footer holds the "К расчёту" button. */
export async function calculateButton(page){await openTab(page,'costs');return page.getByRole('button',{name:'К расчёту',exact:true});}

export async function toCalculation(page){await (await calculateButton(page)).click();}

/** Opens a source panel of a field and picks the document value shown in the given text. */
export async function pickSource(row,value){await row.getByRole('button',{name:'Источники значения'}).click();const panel=row.page().getByRole('dialog',{name:'Источники значения'});await panel.getByRole('row').filter({hasText:value}).getByRole('button',{name:'Изменить'}).click();}
