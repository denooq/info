import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const base = process.env.CUSTOMS_BASE_URL ?? 'http://127.0.0.1:8080';
// Administrator from the server config; the example admin / admin works only on 127.0.0.1 (docs/auth.md).
const admin = { login: process.env.CUSTOMS_ADMIN_LOGIN ?? 'admin', password: process.env.CUSTOMS_ADMIN_PASSWORD ?? 'admin' };
function cookies(response, jar = {}) {
  for (const line of response.headers.getSetCookie()) { const [pair] = line.split(';'); const [name, value] = pair.split('='); if (value === 'deleted') delete jar[name]; else jar[name] = value; }
  return jar;
}
const header = jar => Object.entries(jar).map(([name, value]) => `${name}=${value}`).join('; ');
assert.equal((await fetch(`${base}/api/session`, { method: 'POST' })).status, 401);
assert.equal((await fetch(`${base}/api/registry`)).status, 401);
async function login() {
  const me = await fetch(`${base}/api/auth/me`); const jar = cookies(me); const form = await me.json();
  const response = await fetch(`${base}/api/auth/login`, { method: 'POST', headers: { cookie: header(jar), 'X-CSRF-Token': form.csrfToken, 'Content-Type': 'application/json' }, body: JSON.stringify(admin) });
  assert.equal(response.status, 200, 'administrator login: check auth.admin in the server config');
  cookies(response, jar); return { jar, auth: await response.json() };
}
async function session() {
  const user = await login();
  const response = await fetch(`${base}/api/session`, { method: 'POST', headers: { cookie: header(user.jar), 'X-CSRF-Token': user.auth.csrfToken } });
  assert.equal(response.status, 200);
  cookies(response, user.jar);
  return { ...user, cookie: header(user.jar), state: await response.json() };
}
const a = await session(); const b = await session();
assert.notEqual(a.jar.customs_session, b.jar.customs_session);
async function upload(owner, csrf) {
  const body = new FormData();
  body.set('revision', '0');
  body.set('file', new Blob([readFileSync(new URL('../reference/source-documents/example2/авиа.pdf', import.meta.url))], { type: 'application/pdf' }), 'AWB.pdf');
  return fetch(`${base}/api/documents`, { method: 'POST', headers: { cookie: owner.cookie, 'X-CSRF-Token': csrf }, body });
}
assert.equal((await upload(a, 'invalid')).status, 403);
const accepted = await upload(a, a.state.csrfToken);
assert.equal(accepted.status, 200);
const updated = await accepted.json();
assert.equal(updated.documents.length, 1);
assert.equal(updated.documents[0].name, 'AWB.pdf');
assert.ok(!('storageName' in updated.documents[0]));
const other = await fetch(`${base}/api/session`, { headers: { cookie: b.cookie } });
assert.equal((await other.json()).documents.length, 0);
const foreignDelete = await fetch(`${base}/api/documents/${updated.documents[0].id}`, { method: 'DELETE', headers: { cookie: b.cookie, 'X-CSRF-Token': b.state.csrfToken, 'Content-Type': 'application/json' }, body: JSON.stringify({ revision: 0 }) });
assert.equal(foreignDelete.status, 404);
for (const path of ['/config/local.php', '/reference/expected-output/S116510021328.xml', '/vendor/autoload.php', '/src/bootstrap.php']) assert.equal((await fetch(base + path)).status, 404);
const logout = await fetch(`${base}/api/auth/logout`, { method: 'POST', headers: { cookie: a.cookie, 'X-CSRF-Token': a.auth.csrfToken, 'Content-Type': 'application/json' }, body: '{}' });
assert.equal(logout.status, 200);
assert.equal((await fetch(`${base}/api/session`, { headers: { cookie: a.cookie } })).status, 401);
console.log('HTTP smoke passed: login required, isolated sessions, CSRF, upload, foreign deletion, logout and private paths.');
