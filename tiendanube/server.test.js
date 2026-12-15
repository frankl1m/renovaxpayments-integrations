const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test, before, after, beforeEach } = require('node:test');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'renovax-tiendanube-'));
const { publicKey, privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
fs.writeFileSync(path.join(dir, 'key.pem'), publicKey.export({ type: 'spki', format: 'pem' }));
Object.assign(process.env, {
  APP_URL: 'https://app.test', RENOVAX_API_BASE: 'https://renovax.test', RENOVAX_BEARER_TOKEN: 'token', RENOVAX_WEBHOOK_SECRET: 'rnx',
  TIENDANUBE_APP_ID: '9', TIENDANUBE_CLIENT_SECRET: 'app-secret', TIENDANUBE_STORES: '100, 101', TIENDANUBE_PUBLIC_KEY_FILE: path.join(dir, 'key.pem'),
  TIENDANUBE_USER_AGENT: 'Test (test@example.com)', DATA_FILE: path.join(dir, 'data.json'),
});
const { app } = require('./server');
const http = globalThis.fetch;
let server, base, calls, invoices = {}, tiendanubeDown = false, user = 100;

// Fake RENOVAX (idempotent by client_remote_id, like the real one) and fake Tiendanube.
globalThis.fetch = async (url, init) => {
  const body = init.body ? JSON.parse(init.body) : undefined;
  calls.push({ method: init.method, url, body, headers: init.headers });
  if (url.endsWith('/refund')) return Response.json({ status: 'success' });
  if (url.startsWith('https://renovax.test') && init.method === 'GET') return Response.json(Object.values(invoices).find((i) => url.endsWith(i.id)));
  if (url.startsWith('https://renovax.test')) {
    invoices[body.client_remote_id] ??= { id: `inv${Object.keys(invoices).length + 1}`, pay_url: 'https://pay.test', status: 'pending',
      expires_at: new Date(Date.now() + 9e5).toISOString(), amount: body.amount, currency: body.currency, metadata: body.metadata };
    return Response.json(invoices[body.client_remote_id]);
  }
  if (tiendanubeDown) return Response.json({}, { status: 500 });
  if (url.endsWith('/authorize/token')) return Response.json({ access_token: 'store-token', user_id: user });
  return Response.json({ id: url.endsWith('/transactions') ? 'tx' : 'provider' }, { status: 201 });
};

const hmac = (secret, body) => crypto.createHmac('sha256', secret).update(body).digest('hex');
const post = (url, body, headers) => http(base + url, { method: 'POST', body, headers: { 'Content-Type': 'application/json', ...headers } });
const pay = (attempt, { timestamp = Date.now(), sent, extra } = {}) => {
  const body = JSON.stringify({ store_id: 100, cartId: 555, prices: { total: 50.5, currency: 'ARS' }, payment: { attemptId: attempt }, extra,
    customer: { email: 'ana@example.com' }, billing_address: { first_name: 'Ana', last_name: 'Ruiz', address: 'Calle', number: '1', city: 'Rosario', zipcode: '2000', country: 'AR' } });
  const digest = crypto.createHash('sha256').update(body).digest('base64');
  const signature = crypto.sign('RSA-SHA256', Buffer.from(`https://app.test/payments|${timestamp}|${digest}`), privateKey).toString('base64');
  return post('/payments', sent || body, { 'X-Timestamp': String(timestamp), 'X-Signature': signature });
};
const event = (type, extra = {}) => {
  const body = JSON.stringify({ event_type: type, status: 'confirmed', invoice_id: 'inv1', invoice_amount: '50.50', invoice_currency: 'ARS', currency: 'USDT',
    metadata: { tiendanube_store_id: '100', tiendanube_order_id: '555', tiendanube_attempt_id: 'a1' }, ...extra });
  return post('/webhooks/renovax', body, { 'X-Renovax-Signature': 'sha256=' + hmac('rnx', body) });
};
const sent = (part) => calls.filter((c) => c.url.includes(part));
const settled = () => new Promise((done) => setTimeout(done, 50));

before(() => new Promise((ready) => { server = app.listen(0, () => { base = `http://127.0.0.1:${server.address().port}`; ready(); }); }));
after(() => { server.close(); fs.rmSync(dir, { recursive: true }); });
beforeEach(() => { calls = []; });

test('installs only the allowed stores, with a valid state, and saves the token', async () => {
  const callback = (state) => http(`${base}/oauth/callback?code=c&state=${state}`, { redirect: 'manual', headers: { Cookie: 'rnx_state=abc' } });
  assert.equal((await callback('other')).headers.get('location'), '/install');
  user = 666;
  assert.equal((await callback('abc')).status, 403);
  user = 100;
  assert.equal((await callback('abc')).status, 200);
  assert.equal((await callback('abc')).status, 200);
  assert.deepEqual(sent('/payment_providers').map((c) => c.method), ['POST', 'PUT']);
  assert.equal(sent('/payment_providers')[0].headers.Authorization, 'Bearer store-token');
  assert.deepEqual(JSON.parse(fs.readFileSync(process.env.DATA_FILE)), { 'store:100': { token: 'store-token', providerId: 'provider' } });
});

test('a payment without a valid and recent signature is rejected', async () => {
  assert.equal((await pay('a0', { sent: '{"store_id":100,"prices":{"total":1}}' })).status, 401);
  assert.equal((await pay('a0', { timestamp: Date.now() - 6e5 })).status, 401);
  assert.equal((await post('/payments', undefined, {})).status, 401);
  assert.equal(calls.length, 0);
});

test('creates the invoice with the signed total and one pending transaction', async () => {
  const extra = { callbackUrls: { success: 'https://store.test/ok', cancel: 'javascript:alert(1)' }, total: 1 };
  const first = await pay('a1', { extra });
  assert.equal(first.status, 201);
  assert.equal((await first.json()).redirect_url, 'https://pay.test');
  await pay('a1', { extra });
  await settled();
  const invoice = sent('renovax.test')[0].body;
  assert.deepEqual([invoice.amount, invoice.currency, invoice.success_url, invoice.cancel_url], ['50.50', 'ARS', 'https://store.test/ok', undefined]);
  assert.equal(invoice.billing.address_line1, 'Calle 1');
  assert.equal(sent('/orders/555/transactions').length, 1);
  const { first_event: pending, info } = sent('/orders/555/transactions')[0].body;
  assert.deepEqual([pending.type, pending.status, pending.amount], ['sale', 'pending', { value: '50.50', currency: 'ARS' }]);
  assert.equal(info.external_id, 'inv1');
});

test('reports the payment once, after retrying when the platform is down', async () => {
  assert.equal((await post('/webhooks/renovax', '{}', { 'X-Renovax-Signature': 'sha256=x' })).status, 401);
  assert.equal((await event('invoice.paid', { metadata: {} })).status, 200);
  await event('invoice.paid', { status: 'pending' });
  await event('invoice.expired', { partial: { total: '1' } });
  assert.equal(calls.length, 0);
  tiendanubeDown = true;
  assert.equal((await event('invoice.paid')).status, 503);
  tiendanubeDown = false; calls = [];
  await Promise.all([event('invoice.paid'), event('invoice.paid')]);
  await event('invoice.expired');
  assert.deepEqual(calls.map((c) => [c.url.split('/').slice(-2).join('/'), c.body.status]), [['tx/events', 'success']]);
});

test('a payment whose pending transaction was never created still reaches the order', async () => {
  await event('invoice.expired', { invoice_id: 'inv9' });
  assert.equal(calls.length, 0);
  await event('invoice.paid', { invoice_id: 'inv9' });
  assert.equal(sent('/orders/555/transactions')[0].body.first_event.status, 'success');
});

test('refunds once, in full, and only with the key of the invoice', async () => {
  const refund = (key, value = '50.50', transaction = 'tx') => post(`/refunds?invoice=inv1&key=${key}`,
    JSON.stringify({ store_id: '100', transaction_id: transaction, amount: { value, currency: 'ARS' } }), {});
  const key = hmac('app-secret', 'refund:inv1');
  assert.equal((await refund('x')).status, 401);
  assert.equal((await refund(key, '10.00')).status, 422);
  assert.equal((await refund(key, '50.50', 'other')).status, 422);
  assert.equal(sent('/refund').length, 0);
  assert.deepEqual((await Promise.all([refund(key), refund(key)])).map((r) => r.status), [202, 202]);
  await settled();
  await event('invoice.refunded');
  assert.equal(sent('inv1/refund').length, 1);
  assert.deepEqual(sent('inv1/refund')[0].body, {});
  assert.deepEqual(sent('/events').map((c) => c.body.type), ['refund']);
});

test('privacy webhooks need the signature, and store/redact deletes the store', async () => {
  const privacy = (topic, secret = 'app-secret') => post(`/webhooks/tiendanube/${topic}`, '{"store_id":100}',
    { 'x-linkedstore-hmac-sha256': hmac(secret, '{"store_id":100}') });
  assert.equal((await privacy('store-redact', 'other')).status, 401);
  assert.equal((await privacy('customers-redact')).status, 200);
  assert.equal((await privacy('customers-data-request')).status, 200);
  assert.equal((await privacy('store-redact')).status, 200);
  assert.deepEqual(JSON.parse(fs.readFileSync(process.env.DATA_FILE)), {});
  assert.equal((await pay('a2')).status, 422);
});
