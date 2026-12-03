import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { resolve, sep } from 'node:path';

test('second page shows the v3-filled draft and graph 44 as compact code (name) | number | date rows', async () => {
  const session = JSON.parse(execFileSync('.local-tools/php/php.exe', ['tests/support/v3-review-state.php'], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })).state;
  const fields = JSON.parse(await readFile('resources/registry/fields.v1.json', 'utf8'));
  const catalogs = JSON.parse(await readFile('resources/registry/catalogs.v1.json', 'utf8'));
  const graphs = JSON.parse(await readFile('resources/registry/graphs.im40.v2.json', 'utf8'));
  const editors = JSON.parse(await readFile('resources/registry/graph-editors.im40.v3.json', 'utf8'));
  const edits = [];
  const browser = await chromium.launch({ channel: 'msedge', headless: true, timeout: 10000 });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 960 } });
    await page.route('http://v3-review.test/**', async route => {
      const pathname = new URL(route.request().url()).pathname;
      if (pathname === '/api/registry') return route.fulfill({ json: { fields, catalogs, graphs, editors } });
      if (pathname === '/api/session' || pathname === '/api/rates') return route.fulfill({ json: session });
      if (pathname === '/api/entities') {
        const body = route.request().postDataJSON();
        edits.push(body);
        const record = session.draft.documents.find(item => item.id === body.recordId);
        record[body.fieldId.split('.')[1]] = body.value;
        session.draft.fieldStates[`document/${record.id}/${body.fieldId.split('.')[1]}`] = { status: 'manual', candidateId: null, evidenceIds: [] };
        session.dataRevision++;
        return route.fulfill({ json: session });
      }
      const root = resolve('public/assets-app');
      const path = pathname === '/' ? resolve(root, 'index.html') : resolve(root, '.' + pathname.replace(/^\/assets-app/, ''));
      assert.ok(path.startsWith(root + sep));
      return route.fulfill({ contentType: path.endsWith('.js') ? 'application/javascript' : path.endsWith('.css') ? 'text/css' : 'text/html', body: await readFile(path) });
    });
    await page.goto('http://v3-review.test/');
    await page.getByRole('heading', { name: 'Проверьте данные декларации', exact: true }).waitFor();
    await expect(page.locator('#graph-2 textarea')).toHaveValue(/^Shandong Xilong Machinery Equipment Co. LTD; .*CN; SHANDONG PROVINCE/);
    await expect(page.locator('#graph-8 textarea')).toHaveValue(/^GEOFIX LLP/);
    await expect(page.locator('#graph-2')).not.toContainText('Выберите источник');
    await expect(page.locator('#graph-8')).toContainText('Выберите источник');
    await expect(page.locator('[data-address="goods/goods-1/commodityCode"] input')).toHaveValue('8483405900');

    const rows = page.locator('#graph-44 .document-record-row');
    await expect(rows).toHaveCount(10);
    const cmr = page.locator('#graph-44 .document-record-row[data-document-kind="02016"]');
    await expect(cmr.locator('.document-record-kind')).toContainText('02016 (');
    await expect(cmr.locator('[data-address$="/number"] input')).toHaveValue('SD20260995');
    await expect(cmr.locator('[data-address$="/date"] input')).toHaveValue('2026-10-28');
    await cmr.locator('[data-address$="/number"]').getByText('Источник', { exact: true }).focus();
    await expect(page.locator('.floating-source')).toContainText('02016-СМР.pdf, стр. 1');

    const packing = page.locator('#graph-44 .document-record-row[data-document-kind="04131"]');
    const number = packing.locator('[data-address$="/number"]');
    await expect(number.locator('input')).toHaveValue('н/д');
    await expect(number).toHaveClass(/is-default/);
    await expect(number).toContainText('не найдено в документе');
    await expect(packing.locator('[data-address$="/date"]')).not.toHaveClass(/is-default/);
    assert.equal(await page.locator('#graph-44').getByText('Удалить запись').count(), 0);
    assert.equal(await page.locator('#graph-44 [data-address$="/presentationCode"]').count(), 0);

    await number.locator('input').fill('PL-77');
    await number.locator('input').press('Tab');
    await expect(number).not.toHaveClass(/is-default/);
    assert.equal(edits.length, 1);
    assert.equal(edits[0].fieldId, 'document.number');
    assert.equal(edits[0].value, 'PL-77');
    assert.equal(edits[0].kind, '04131');
    await page.screenshot({ path: '.local-tools/v3-review-graph44.png', fullPage: false, clip: await page.locator('#graph-44').boundingBox() });

    await page.setViewportSize({ width: 390, height: 844 });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
    assert.ok(overflow <= 1, `horizontal overflow ${overflow}px`);
  } finally { await browser.close(); }
});
