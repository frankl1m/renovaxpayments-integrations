const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { test, before, after, beforeEach } = require('node:test');

Object.assign(process.env, {
  RENOVAX_API_BASE: 'https://renovax.test', RENOVAX_BEARER_TOKEN: 'token', RENOVAX_WEBHOOK_SECRET: 'rnx',
  SHOPIFY_SHOP: 'shop.test', SHOPIFY_ADMIN_TOKEN: 'token', SHOPIFY_WEBHOOK_SECRET: 'shp',
});
const { app } = require('./server');
const http = globalThis.fetch;
let server, base, order, invoices, calls;

// Fake RENOVAX (idempotent by client_remote_id, like the real one) and fake Shopify.
globalThis.fetch = async (url, init) => {
  const body = JSON.parse(init.body);
  if (url.startsWith('https://renovax.test')) {
    invoices[body.client_remote_id] ??= { id: `inv${Object.keys(invoices).length + 1}`, pay_url: 'https://pay.test',
      status: 'pending', expires_at: new Date(Date.now() + 9e5).toISOString(), amount: body.amount, currency: body.currency };
    return Response.json(invoices[body.client_remote_id]);
  }
  const name = /orderMarkAsPaid|orderCancel|orderUpdate|order\(id/.exec(body.query)[0];
  calls.push(name);
  if (name === 'orderUpdate') order.note = body.variables.input.note;
  if (name === 'orderMarkAsPaid') order.displayFinancialStatus = 'PAID';
  if (name === 'orderCancel') order.cancelledAt = 'now';
  return Response.json({ data: { order, orderMarkAsPaid: {}, orderCancel: {}, orderUpdate: {} } });
};

const post = (path, data, headers) => {
  const body = JSON.stringify(data);
  return http(base + path, { method: 'POST', body, headers: { 'Content-Type': 'application/json', ...headers(body) } });
};
const created = () => post('/webhooks/shopify/orders-create',
  { id: 1, name: '#1', total_price: '50.00', currency: 'USD', gateway: 'RENOVAX Payments' },
  (body) => ({ 'X-Shopify-Hmac-Sha256': crypto.createHmac('sha256', 'shp').update(body).digest('base64') }));
const event = (type, extra = {}) => post('/webhooks/renovax',
  { event_type: type, status: 'confirmed', invoice_id: 'inv1', invoice_amount: '50.00', invoice_currency: 'USD',
    metadata: { shopify_order_id: '1' }, ...extra },
  (body) => ({ 'X-Renovax-Signature': 'sha256=' + crypto.createHmac('sha256', 'rnx').update(body).digest('hex'),
    'X-Renovax-Event-Id': crypto.randomUUID() }));
const did = (name) => calls.filter((c) => c === name).length;

before(() => new Promise((ready) => { server = app.listen(0, () => { base = `http://127.0.0.1:${server.address().port}`; ready(); }); }));
after(() => server.close());
beforeEach(() => {
  invoices = {}; calls = [];
  order = { id: 'gid://shopify/Order/1', cancelledAt: null, displayFinancialStatus: 'PENDING', note: 'Leave at the door',
    totalPriceSet: { shopMoney: { amount: '50.0', currencyCode: 'USD' } } };
});

test('a short signature or an empty body is rejected without stopping the server', async () => {
  for (const path of ['/webhooks/shopify/orders-create', '/webhooks/renovax']) {
    for (const body of ['{}', undefined]) {
      const headers = { 'X-Shopify-Hmac-Sha256': 'short', 'X-Renovax-Signature': 'sha256=é'.normalize('NFC') };
      assert.equal((await http(base + path, { method: 'POST', body, headers })).status, 401);
    }
  }
});

test('a redelivered order adds one note, keeps the customer note and replaces a dead invoice', async () => {
  await created(); await created();
  assert.match(order.note, /^Leave at the door\nRENOVAX Payments invoice inv1\n/);
  assert.equal(did('orderUpdate'), 1);
  invoices['1'].status = 'expired';
  assert.equal((await (await created()).json()).invoice_id, 'inv2');
  await event('invoice.expired', { status: 'expired' });
  assert.equal(did('orderCancel'), 0, 'the old invoice must not cancel the order');
  await event('invoice.expired', { status: 'expired', invoice_id: 'inv2' });
  assert.equal(did('orderCancel'), 1);
});

test('only a confirmed payment of the order total marks it as paid', async () => {
  await event('invoice.paid', { status: 'pending' });
  await event('invoice.paid', { invoice_amount: '5.00' });
  await event('invoice.paid', { invoice_currency: 'MXN' });
  assert.equal(did('orderMarkAsPaid'), 0);
  await event('invoice.paid'); await event('invoice.paid');
  assert.equal(did('orderMarkAsPaid'), 1);
  await event('invoice.expired', { status: 'expired' });
  assert.equal(did('orderCancel'), 0);
});

test('a partial payment is not canceled on expiry, and a late payment of a canceled order is noted', async () => {
  await event('invoice.expired', { status: 'expired', partial: { total: '10' } });
  assert.equal(did('orderCancel'), 0);
  order.cancelledAt = 'now';
  assert.equal((await event('invoice.paid')).status, 200);
  assert.equal(did('orderMarkAsPaid'), 0);
  assert.match(order.note, /Manual review/);
});
