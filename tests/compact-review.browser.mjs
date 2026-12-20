import { test } from 'node:test';
import assert from 'node:assert/strict';
import {newPage} from './support/auth.mjs';
import { chromium, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { resolve, sep } from 'node:path';
import { calculateButton, massCard, openTab, saveMass } from './support/tabs.mjs';import {chooseTnved,tnvedValue} from './support/tnved.mjs';


test('compact review uses one desktop column, single values without choice buttons, sources and mobile reflow', async () => {
  const fixture = JSON.parse(process.env.COMPACT_REVIEW_STATE_PATH
    ? await readFile(process.env.COMPACT_REVIEW_STATE_PATH, 'utf8')
    : execFileSync('.local-tools/php/php.exe', ['tests/support/create-review-session.php'], { encoding: 'utf8' }));
  const session = fixture.state;
  const fields = JSON.parse(await readFile('resources/registry/fields.v1.json', 'utf8'));
  const catalogs = JSON.parse(await readFile('resources/registry/catalogs.v1.json', 'utf8'));
  const graphs = JSON.parse(await readFile('resources/registry/graphs.im40.v2.json', 'utf8'));
  const editors = JSON.parse(await readFile('resources/registry/graph-editors.im40.v3.json', 'utf8'));
  session.draft.declaration.invoiceCurrency = 'USD';
  session.draft.rates = [{ id: 'rate-usd', currency: 'USD', value: '34.32', nominal: '100', date: '2026-11-23', source: 'https://nationalbank.kz' }];
  session.draft.fieldStates['rate/rate-usd/value'] = { status: 'nbk', candidateId: null, evidenceIds: [] };
  session.draft.rates.push({ id: 'rate-cny', currency: 'CNY', value: '64.5', nominal: '1', date: '2026-11-23', source: 'https://nationalbank.kz' });
  session.draft.fieldStates['rate/rate-cny/value'] = { status: 'nbk', candidateId: null, evidenceIds: [] };
  session.intake = { blocks: [{ id: 'blk-invoice', fileId: 'file-invoice', fromPage: 1, toPage: 1, code: '04021', name: 'Счет-фактура (инвойс) к договору', origin: 'auto', label: 'инвойс.pdf', recordId: 'record-invoice' }], pending: false, error: null };
  session.documents = [{ id: 'file-invoice', name: 'инвойс.pdf', mime: 'application/pdf', size: 1024, pages: 1, status: 'recognized', documentKind: '04021' }];
  session.draft.documents = [{ id: 'record-invoice', kind: '04021', name: 'Счет-фактура (инвойс) к договору', number: 'INV-42', date: '2026-10-28', presentationCode: '0', dateRequired: true, documentIds: ['file-invoice'], goodsIds: ['goods-1'] }];
  session.evidence.country = { documentId: 'source', documentName: 'Экспортная декларация.pdf', page: 1, quote: 'CHINA' };
  session.evidence.delivery = { documentId: 'source', documentName: 'invoice.pdf', page: 1, quote: 'CPT ALMATY; HS 29153100' };
  for (const [id, fieldId, value, valid, evidence] of [
    ['country', 'declaration.dispatchCountry', 'CN', true, 'country'],
    ['wrong-delivery', 'declaration.deliveryCode', '29153100', false, 'delivery'],
  ]) {
    const key = fieldId.split('.')[1]; const address = `declaration/_/${key}`;
    session.candidates[id] = { id, fieldId, address, entityId: null, value, unit: null, valid, issues: valid ? [] : ['Значение не соответствует условиям поставки.'], evidenceIds: [evidence] };
    if (valid) {
      session.draft.declaration[key] = value;
      session.draft.fieldStates[address] = { status: 'auto', candidateId: id, evidenceIds: [evidence] };
    }
  }
  const deliveryEditor = session.graphProjection.editors.find(item => item.graphId === '20' && item.entityId === null);
  deliveryEditor.value = 'CPT Алматы'; deliveryEditor.status = 'auto'; deliveryEditor.evidenceIds = ['delivery'];
  deliveryEditor.choices = [{ id: 'delivery', value: 'CPT Алматы', evidenceIds: ['delivery'] }];
  const transactionEditor = session.graphProjection.editors.find(item => item.graphId === '24');
  Object.assign(transactionEditor, { status: 'auto', origin: 'profile' });
  const browser = await chromium.launch({ channel: 'msedge', headless: true, timeout: 10000 });
  try {
    const page = await newPage(browser,{ viewport: { width: 1440, height: 960 } });
    await page.route('http://compact-review.test/**', async route => {
      const pathname = new URL(route.request().url()).pathname;
      if (pathname === '/api/registry') return route.fulfill({ json: { fields, catalogs, graphs, editors } });
      if (pathname === '/api/session') return route.fulfill({ json: session });
      if (pathname === '/api/classifiers/tnved') return route.fulfill({ json: { version: 'fixture-tnved', items: [{ code: '2915310000', name: 'этилацетат', fullName: '2915310000 — Этилацетат', sourceUrl: 'https://eec.eaeunion.org/', page: 20 }] } });
      if (pathname === '/api/rates') return route.fulfill({ json: session });
      if (pathname === '/api/intake/next') { session.phase = 'reviewing'; return route.fulfill({ json: session }); }
      if (pathname === '/api/rates/manual') {
        const body = route.request().postDataJSON();
        const quote = session.draft.rates.find(rate => rate.currency === body.currency);
        assert.ok(body.reason); Object.assign(quote, { value: body.value, nominal: '1', source: 'manual', manualReason: body.reason });
        session.draft.fieldStates[`rate/${quote.id}/value`] = { status: 'manual', candidateId: null, evidenceIds: [] };
        session.dataRevision++; session.graphProjection.dataRevision = session.dataRevision;
        return route.fulfill({ json: session });
      }
      if (pathname === '/api/entities') {
        const body = route.request().postDataJSON();
        const field = fields.fields.find(item => item.id === body.fieldId);
        const record = session.draft.documents.find(item => item.id === body.recordId);
        assert.ok(field && record);
        record[field.key] = body.value; session.dataRevision++;
        session.graphProjection.dataRevision = session.dataRevision;
        return route.fulfill({ json: session });
      }
      if (pathname === '/api/draft') {
        const body = route.request().postDataJSON();
        const change = body.changes[0];
        session.testLastDraftChange = change;
        const field = fields.fields.find(field => field.id === change.fieldId);
        const address = `${field.scope}/${change.entityId ?? '_'}/${field.key}`;
        const candidate = session.candidates[change.candidateId];
        const row = field.scope === 'declaration' ? session.draft.declaration : session.draft.goods.find(row => row.id === change.entityId);
        row[field.key] = candidate ? candidate.value : change.value;
        session.draft.fieldStates[address] = { status: candidate ? 'selected' : 'manual', candidateId: candidate?.id ?? null, evidenceIds: candidate?.evidenceIds ?? [] };
        for (const editor of session.graphProjection.editors) for (const input of [...editor.inputs, ...(editor.popupInputs ?? [])]) if (input.address === address) input.value = row[field.key];
        session.validation.errors = session.validation.errors.filter(error => error.address !== address);
        session.validation.count = session.validation.errors.length; session.validation.valid = session.validation.count === 0; session.graphProjection.dataRevision = session.dataRevision + 1;
        session.dataRevision++;
        return route.fulfill({ json: session });
      }
      const root = resolve('public/assets-app');
      const path = pathname === '/' ? resolve(root, 'index.html') : resolve(root, '.' + pathname.replace(/^\/assets-app/, ''));
      assert.ok(path.startsWith(root + sep));
      return route.fulfill({ contentType: path.endsWith('.js') ? 'application/javascript' : path.endsWith('.css') ? 'text/css' : 'text/html', body: await readFile(path) });
    });
    await page.goto('http://compact-review.test/#dt40');
    await page.getByRole('heading', { name: 'Проверьте данные декларации', exact: true }).waitFor();
    // Parties: graph rows stacked in one column inside their blocks.
    const layout = await page.locator('.review-page .graph-row').evaluateAll(rows => rows.slice(0, 2).map(row => row.getBoundingClientRect()).map(r => ({ top: r.top, left: r.left, height: r.height })));
    assert.ok(layout[1].top > layout[0].top); assert.ok(Math.abs(layout[1].left - layout[0].left) < 1);
    assert.equal(await page.locator('.validation-summary').count(), 0);
    assert.equal(await page.locator('.review-page details.notice').count(), 0);
    // Transport: the country is a searchable catalog with a source panel instead of choice buttons.
    await openTab(page, 'transport');
    const country = page.locator('[data-address="declaration/_/dispatchCountry"]');
    await expect(country.locator('input[role="combobox"]')).toHaveValue(/^CN/); assert.equal(await country.locator('.candidate-list button').count(), 0);
    await country.getByRole('button', { name: 'Источники значения' }).click(); await expect(page.getByRole('dialog', { name: 'Источники значения' })).toContainText('Экспортная декларация.pdf'); await page.keyboard.press('Escape');
    await expect(page.locator('#graph-17').getByRole('combobox')).toHaveValue(/KZ/);
    // Costs: delivery terms and transaction nature are single descriptive editors.
    await openTab(page, 'costs');
    // Graph 20 is composed from its window fields.
    await expect(page.locator('#graph-20 input[aria-label="Графа 20: значение"]')).toHaveValue('CPT Алматы');
    await expect(page.locator('#graph-24 input[aria-label="Графа 24: значение"]')).toHaveValue('010 00');
    // Graph 44 lives on the documents tab.
    await page.locator('#tab-documents').click(); await page.locator('.documents-table').waitFor();
    const invoiceRow = page.locator('.documents-table [data-block="blk-invoice"]');
    await expect(invoiceRow).toContainText('04021'); await expect(invoiceRow).toContainText('Счет-фактура (инвойс) к договору');
    await expect(invoiceRow.locator('.document-record-kind')).toHaveAttribute('title', 'инвойс.pdf');
    const invoiceNumber = invoiceRow.locator('[data-address="document/record-invoice/number"] input');
    await invoiceNumber.fill('INV-43'); await invoiceNumber.press('Tab'); await expect(invoiceNumber).toHaveValue('INV-43'); assert.equal(session.draft.documents[0].number, 'INV-43');
    await page.getByRole('button', { name: 'Распознать', exact: true }).click(); await page.getByRole('heading', { name: 'Проверьте данные декларации', exact: true }).waitFor();
    // Goods: TN VED search fills graph 33.
    await openTab(page, 'goods');
    await page.getByRole('button', { name: 'Изменить графу 33' }).first().click();
    const tnved = page.locator('#tnved-search-goods-1');
    await expect(page.locator('.tnved-results')).toHaveCount(0); await tnved.fill('этилацетат'); await page.getByRole('button', { name: 'Найти' }).click();
    await expect(page.locator('.tnved-results')).toContainText('2915310000'); await expect(page.getByRole('link', { name: 'Источник, стр. 20' })).toHaveAttribute('href', 'https://eec.eaeunion.org/');
    await page.locator('.tnved-result').click(); await expect(tnvedValue(page,'goods-1')).toHaveValue(/^2915310000 — /);
    // Costs: graph 23 rates.
    await openTab(page, 'costs');
    await expect(page.locator('#graph-22 .graph-summary')).toContainText('USD 0,3432'); await page.getByRole('button', { name: 'Изменить графы 22 и 23' }).click();
    const usdRate = page.getByLabel('Курс USD к KZT');
    await expect(usdRate).toHaveValue('0.3432'); assert.equal(await page.locator('#graph-23').getByText('Кратность', { exact: true }).count(), 0);
    await page.setViewportSize({ width: 1280, height: 960 });
    const rateRows = page.locator('#graph-23 .graph-rate-row'); await expect(rateRows).toHaveCount(2);
    const [cnyBox, usdBox] = await Promise.all([rateRows.nth(0).boundingBox(), rateRows.nth(1).boundingBox()]); assert.ok(Math.abs(cnyBox.y - usdBox.y) < 2, 'rates share one line');
    await expect(page.locator('#graph-23 .graph-rate-source')).toHaveText('НБРК на 23.11.2026'); assert.equal(await page.locator('#graph-23 .graph-rates').getByText('НБРК', { exact: false }).count(), 1);
    await page.setViewportSize({ width: 1440, height: 960 });
    // The NBK rate needs no confirmation and is read-only; a manual rate only after a source failure, with a reason.
    await expect(usdRate).toHaveAttribute('readonly', ''); await expect(page.getByLabel('Обоснование курса USD')).toHaveCount(0);
    const usd = session.draft.rates.find(rate => rate.id === 'rate-usd'); Object.assign(usd, { value: null, nominal: null, source: null }); session.draft.fieldStates['rate/rate-usd/value'] = { status: 'missing', candidateId: null, evidenceIds: [] };
    await page.reload(); await openTab(page, 'costs');
    await expect(rateRows.filter({ has: usdRate })).toContainText('Курс НБРК не получен'); await expect(usdRate).not.toHaveAttribute('readonly', '');
    const reason = page.getByLabel('Обоснование курса USD');
    await usdRate.fill('450.123'); await reason.focus(); await reason.blur(); await expect(page.locator('#notifications [role="alert"]')).toContainText('Укажите обоснование');
    // A click on a field message moves the focus to the field (design system, Notification).
    await usdRate.focus(); await page.locator('#notifications [role="alert"]').filter({ hasText: 'Укажите обоснование' }).locator('.notification-body').click(); await expect(reason).toBeFocused();
    await reason.fill('НБРК недоступен'); await reason.blur(); await expect(rateRows.filter({ has: usdRate })).toContainText('Введено вручную при сбое НБРК'); await expect(page.locator('#graph-23 .graph-rate-source')).toHaveCount(0); await expect(usdRate).toHaveValue('450.123');
    // Goods: gross mass alternatives are offered in the source panel, by click only.
    await openTab(page, 'goods');
    // Graphs 35/38 are one card of requisites (UI-04): the pencil opens gross, net and the mass without packaging.
    let card = await massCard(page); const gross = card.locator('[data-address="goods/goods-1/grossMass"]'); const panel = page.getByRole('dialog', { name: 'Источники значения' });
    assert.equal(await gross.locator('.candidate-list button').count(), 0);
    await gross.getByRole('button', { name: 'Источники значения' }).hover(); await expect(panel).toHaveCount(0);
    await gross.getByRole('button', { name: 'Источники значения' }).click(); await expect(panel.getByRole('row').filter({ hasText: '27860 кг' })).toContainText('CMR'); await expect(panel.getByRole('button', { name: 'Изменить' })).toHaveCount(2);
    await panel.getByRole('row').filter({ hasText: '27860 кг' }).getByRole('button', { name: 'Изменить' }).click(); await expect(gross.locator('textarea')).toHaveValue('27860');
    await saveMass(card); assert.equal(session.draft.goods[0].grossMass, '27860', JSON.stringify(session.testLastDraftChange));
    card = await massCard(page); await gross.locator('textarea').fill('28000'); await saveMass(card);
    card = await massCard(page); await expect(gross.getByText('Введено вручную', { exact: true })).toBeVisible();
    await page.screenshot({ path: '.local-tools/compact-review-desktop.png', fullPage: false });
    await page.setViewportSize({ width: 390, height: 844 });
    const offenders = () => page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, width: innerWidth, offenders: [...document.querySelectorAll('body *')].map(node => ({ tag: node.tagName, cls: String(node.className), right: Math.round(node.getBoundingClientRect().right) })).filter(item => item.right > innerWidth + 1).slice(0, 12) }));
    const narrowLayout = await offenders(); assert.ok(narrowLayout.scrollWidth <= narrowLayout.width, JSON.stringify(narrowLayout));
    await gross.scrollIntoViewIfNeeded(); await page.screenshot({ path: '.local-tools/compact-review-mobile.png' });
    await page.setViewportSize({ width: 195, height: 700 });
    const zoomLayout = await offenders(); assert.ok(zoomLayout.scrollWidth <= zoomLayout.width, JSON.stringify(zoomLayout));
    const narrowInput = await gross.locator('textarea').evaluate(input => { const r = input.getBoundingClientRect(); return r.width > 0 && r.left >= 0 && r.right <= innerWidth; });
    assert.equal(narrowInput, true);
    await page.setViewportSize({ width: 1440, height: 960 });
    // A warning alone does not block the calculation.
    session.draft.documents[0].date = null;
    const validation = session.reviewValidation ?? session.validation;
    validation.errors = validation.errors.filter(error => error.address !== 'goods/goods-1/grossMass'); validation.valid = true;
    if (session.calculationValidation) { session.calculationValidation.errors = session.calculationValidation.errors.filter(error => error.address !== 'goods/goods-1/grossMass'); session.calculationValidation.valid = session.calculationValidation.errors.length === 0; }
    validation.errors.push({ address: 'document/record-invoice/date', graphId: '44', code: 'DOCUMENT_DATE', message: '04021: не указана дата', severity: 'warning' });
    validation.count = validation.errors.length;
    await page.reload(); await page.getByRole('heading', { name: 'Проверьте данные декларации', exact: true }).waitFor();
    await expect(await calculateButton(page)).toBeEnabled();
  } finally { await browser.close(); }
});
