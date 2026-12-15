const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test, after, before, beforeEach } = require('node:test');

const SECRET = 'QKJkxLNKSu22POC5UzxTBMoUQolefDPs';
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'renovax-ecwid-'));
Object.assign(process.env, { PUBLIC_URL: 'https://pay.test', RENOVAX_API_BASE: 'https://renovax.test', RENOVAX_BEARER_TOKEN: 't', RENOVAX_WEBHOOK_SECRET: 'rnx',
  ECWID_STORE_ID: '1003', ECWID_CLIENT_SECRET: SECRET, ECWID_ACCESS_TOKEN: 'secret_x', DATA_FILE: path.join(dir, 'data.json') });
const { app } = require('./server');

// Stands in for both RENOVAX Payments (idempotent by client_remote_id) and the Ecwid API.
const http = globalThis.fetch;
const invoices = new Map();
let order, updates, ecwidStatus;
globalThis.fetch = async (url, init = {}) => {
  if (url.startsWith('https://app.ecwid.com/api/v3/1003/orders/')) {
    assert.equal(init.headers.Authorization, 'Bearer secret_x');
    if (ecwidStatus !== 200) return Response.json({}, { status: ecwidStatus });
    if (init.method === 'GET') return Response.json(order || {}, { status: order ? 200 : 404 });
    assert.ok(url.includes('/transaction_'));
    updates.push(JSON.parse(init.body));
    if (order) Object.assign(order, updates.at(-1));
    return Response.json({ updateCount: 1 });
  }
  if (init.method === 'GET') return Response.json([...invoices.values()].find(({ id }) => url.endsWith(id)));
  const body = JSON.parse(init.body);
  if (!invoices.has(body.client_remote_id)) {
    const id = `inv${invoices.size + 1}x`;
    invoices.set(body.client_remote_id, { ...body, id, status: 'pending', expires_at: new Date(Date.now() + 9e5).toISOString(), pay_url: `https://renovax.test/pay/${id}` });
  }
  return Response.json(invoices.get(body.client_remote_id));
};

let server, base;
before(() => new Promise((ready) => { server = app.listen(0, () => { base = `http://127.0.0.1:${server.address().port}`; ready(); }); }));
after(() => { server.close(); fs.rmSync(dir, { recursive: true }); });
beforeEach(() => { order = { id: 'Q7WML', total: 265.3, paymentStatus: 'INCOMPLETE' }; updates = []; ecwidStatus = 200; });

const encrypt = (data, secret = SECRET) => {
  const iv = crypto.randomBytes(16);
  const cipher = crypto.createCipheriv('aes-128-gcm', secret.slice(0, 16), iv);
  return Buffer.concat([iv, cipher.update(JSON.stringify(data)), cipher.final(), cipher.getAuthTag()]).toString('base64url');
};
const pay = async (transaction, { total = 265.3, storeId = 1003, secret } = {}) => {
  const data = { storeId, returnUrl: `https://app.ecwid.com/custompaymentapps/1003?orderId=56&key=${transaction}`, lang: 'es', token: 'secret_x', cart: { currency: 'USD', order: {
    id: 'Q7WML', referenceTransactionId: `transaction_${transaction}`, total, email: 'ana@example.com',
    shippingPerson: { name: 'Ana Núñez', street: 'Calle 1\nPiso 2', city: 'San Diego', countryCode: 'US', postalCode: '92007', stateOrProvinceCode: 'CA' } } } };
  const response = await http(`${base}/pay`, { method: 'POST', redirect: 'manual', body: new URLSearchParams({ data: 'x', enc_data: encrypt(data, secret) }) });
  const id = response.headers.get('location')?.split('/').pop();
  return { status: response.status, id, invoice: [...invoices.values()].find((one) => one.id === id) };
};
const send = (invoice, event_type, changes = {}, secret = 'rnx') => {
  const body = JSON.stringify({ event_type, status: 'confirmed', invoice_id: invoice.id, invoice_amount: '265.30000000', invoice_currency: 'USD', metadata: invoice.metadata, ...changes });
  return http(`${base}/webhooks/renovax`, { method: 'POST', body, headers: { 'X-Renovax-Signature': 'sha256=' + crypto.createHmac('sha256', secret).update(body).digest('hex') } });
};
const visit = async (url) => (await http(url.replace('https://pay.test', base), { redirect: 'manual' })).headers.get('location');

test('only requests encrypted by this app for this store start a payment', async () => {
  assert.equal((await pay('0', { secret: 'x'.repeat(32) })).status, 401);
  assert.equal((await pay('0', { storeId: 9 })).status, 401);
  assert.equal((await http(`${base}/pay`, { method: 'POST' })).status, 401);
  assert.equal(invoices.size, 0);
});

test('a double click reuses the invoice; an expired one or a new amount gets another', async () => {
  const first = await pay('1');
  assert.equal(first.status, 303);
  assert.equal(first.invoice.amount, '265.3');
  assert.ok(first.invoice.success_url.length < 255); // the API stores up to 255 characters
  assert.deepEqual([first.invoice.customer_name, first.invoice.shipping.address_line2], ['Ana Núñez', 'Piso 2']);
  assert.equal((await pay('1')).id, first.id);
  first.invoice.status = 'expired';
  const second = await pay('1');
  assert.notEqual(second.id, first.id);
  assert.equal((await pay('1')).id, second.id);
  assert.notEqual((await pay('1', { total: 300 })).id, second.id);
});

test('the order is paid in Ecwid before the customer returns, and once', async () => {
  const { invoice } = await pay('2');
  assert.match(await visit(invoice.cancel_url), /key=2&errorMsg=El%20pago/);
  assert.equal(await visit(invoice.success_url), 'https://app.ecwid.com/custompaymentapps/1003?orderId=56&key=2');
  assert.equal(updates.length, 0);
  invoice.status = 'confirmed';
  await Promise.all([visit(invoice.success_url), send(invoice, 'invoice.paid')]);
  assert.deepEqual(updates, [{ paymentStatus: 'PAID', externalTransactionId: invoice.id }]);

  order.paymentStatus = 'REFUNDED';
  await send(invoice, 'invoice.paid');
  await send(invoice, 'invoice.expired', { status: 'expired' });
  assert.equal(updates.length, 1);
  await send({ ...invoice, id: 'second' }, 'invoice.paid');
  await send({ ...invoice, id: 'second' }, 'invoice.paid');
  assert.equal(updates.length, 2);
  assert.match(order.privateAdminNotes, /another payment.*second/);
  assert.equal(order.paymentStatus, 'REFUNDED');
});

test('what does not cover the order is left for review', async () => {
  const { invoice } = await pay('3');
  for (const [type, changes] of [['invoice.partial', { status: 'partially_paid' }], ['invoice.paid', { invoice_currency: 'EUR' }],
    ['invoice.paid', { invoice_amount: '10' }], ['invoice.paid', { status: 'under_review' }]]) {
    order = { total: 265.3, paymentStatus: 'INCOMPLETE' };
    assert.equal((await send(invoice, type, changes)).status, 200);
    assert.equal(order.paymentStatus, 'AWAITING_PAYMENT');
  }
  await send(invoice, 'invoice.paid');
  assert.equal(order.paymentStatus, 'PAID');
});

test('webhook signature, other shops, unreadable orders and errors', async () => {
  const { invoice } = await pay('4');
  assert.equal((await send(invoice, 'invoice.paid', {}, 'bad')).status, 401);
  assert.equal((await send(invoice, 'invoice.paid', { metadata: { ...invoice.metadata, ecwid_store: '9' } })).status, 200);
  ecwidStatus = 500;
  assert.equal((await send(invoice, 'invoice.paid')).status, 503);
  assert.equal(updates.length, 0);
  ecwidStatus = 200;
  order = null;
  assert.equal((await send(invoice, 'invoice.paid')).status, 200);
  assert.equal(updates[0].paymentStatus, 'PAID');
});
