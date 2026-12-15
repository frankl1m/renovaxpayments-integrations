const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test, after, before } = require('node:test');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'renovax-js-'));
Object.assign(process.env, { PUBLIC_URL: 'https://pay.test', RENOVAX_API_BASE: 'https://renovax.test', RENOVAX_BEARER_TOKEN: 't',
  RENOVAX_WEBHOOK_SECRET: 'rnx', JUMPSELLER_KEY: 'shop', JUMPSELLER_SECRET: 'secret', DATA_FILE: path.join(dir, 'data.json') });
const { sign } = require('./lib/signature');
const { app } = require('./server');

// Stands in for both RENOVAX Payments (idempotent by client_remote_id) and Jumpseller.
const http = globalThis.fetch;
const invoices = new Map();
const callbacks = [];
let jumpsellerStatus = 200;
globalThis.fetch = async (url, init = {}) => {
  if (url.includes('/external_payment_notification/')) {
    const params = Object.fromEntries(init.body);
    assert.equal(params.x_signature, sign(params, 'secret'));
    callbacks.push(params);
    return new Response('', { status: jumpsellerStatus });
  }
  if (init.method === 'GET') return Response.json([...invoices.values()].find(({ id }) => url.endsWith(id)));
  const body = JSON.parse(init.body);
  if (!invoices.has(body.client_remote_id)) {
    const id = `inv${invoices.size + 1}`;
    invoices.set(body.client_remote_id, { ...body, id, status: 'pending', expires_at: new Date(Date.now() + 9e5).toISOString(), pay_url: `https://renovax.test/pay/${id}` });
  }
  return Response.json(invoices.get(body.client_remote_id));
};

let server, base;
before(() => new Promise((ready) => { server = app.listen(0, () => { base = `http://127.0.0.1:${server.address().port}`; ready(); }); }));
after(() => { server.close(); fs.rmSync(dir, { recursive: true }); });

const shop = 'https://demo.test/checkout/external_payment_';
const pay = async (reference, changes = {}, signature) => {
  const params = { x_url_complete: `${shop}complete/${reference}`, x_url_callback: `${shop}notification/${reference}`, x_url_cancel: `${shop}cancel/${reference}`,
    x_account_id: 'shop', x_amount: '123.0', x_tax: '23.0', x_currency: 'EUR', x_reference: reference, x_description: 'a\\nb €',
    x_customer_email: 'ana@example.com', x_customer_billing_first_name: 'Ana', x_customer_billing_last_name: 'Núñez', x_customer_billing_address1: 'Calle 1',
    x_customer_billing_city: 'Oporto', x_customer_billing_zip: '4050', x_customer_billing_country: 'ES', x_customer_billing_address2: '', ...changes };
  const response = await http(`${base}/pay`, { method: 'POST', redirect: 'manual', body: new URLSearchParams({ ...params, x_signature: signature ?? sign(params, 'secret') }) });
  const id = response.headers.get('location')?.split('/').pop();
  return { status: response.status, id, invoice: [...invoices.values()].find((one) => one.id === id) };
};
const send = (invoice, event_type, changes = {}, secret = 'rnx') => {
  const body = JSON.stringify({ event_type, status: 'confirmed', invoice_id: invoice.id, invoice_amount: '123.00000000', invoice_currency: 'EUR', metadata: invoice.metadata, ...changes });
  return http(`${base}/webhooks/renovax`, { method: 'POST', body, headers: { 'X-Renovax-Signature': 'sha256=' + crypto.createHmac('sha256', secret).update(body).digest('hex') } });
};
const visit = async (url) => new URL((await http(url.replace('https://pay.test', base), { redirect: 'manual' })).headers.get('location'));

test('signature matches the example in the Jumpseller docs', () => {
  assert.equal(sign({ x_shop_name: 'Manchester Plant ', x_account_id: '223504', x_amount: '123.0', x_currency: 'EUR', x_reference: '1001', x_result: 'completed',
    x_timestamp: '2014-03-24T12:15:41Z', x_message: '\\nProducto:\\n1 x Energise EDT 125 ML: 29.500 EUR\\nImpuesto: €6.785,00' }, 'external_payment_gateway_password'),
  'd5dbffd999d4cbf70de494b4eec410d68deb540de13ebf5cfc03903c78bbd496');
});

test('only signed orders of this account start a payment', async () => {
  assert.equal((await pay('1', {}, 'bad')).status, 401);
  assert.equal((await pay('1', { x_account_id: 'other' })).status, 401);
  assert.equal(invoices.size, 0);
});

test('a double click reuses the invoice; an expired one or a new amount gets another', async () => {
  const first = await pay('2');
  assert.equal(first.status, 303);
  assert.ok(first.invoice.success_url.length < 255); // the API stores up to 255 characters
  assert.equal(first.invoice.billing.city, 'Oporto');
  assert.equal((await pay('2')).id, first.id);
  first.invoice.status = 'expired';
  const second = await pay('2');
  assert.notEqual(second.id, first.id);
  assert.equal((await pay('2')).id, second.id);
  const third = await pay('2', { x_amount: '150.0' });
  assert.ok(![first.id, second.id].includes(third.id));
});

test('the customer goes back with a signed result that is only "completed" when paid', async () => {
  const { invoice } = await pay('3');
  for (const [url, status, where, result] of [
    [invoice.success_url, 'pending', 'complete', 'pending'],
    [invoice.cancel_url, 'pending', 'cancel', 'failed'],
    [invoice.success_url, 'confirmed', 'complete', 'completed'],
  ]) {
    invoice.status = status;
    const target = await visit(url);
    const params = Object.fromEntries(target.searchParams);
    assert.equal(target.pathname, `/checkout/external_payment_${where}/3`);
    assert.deepEqual([params.x_result, params.x_amount, params.x_tax, params.x_reference], [result, '123.0', '23.0', '3']);
    assert.equal(params.x_signature, sign(params, 'secret'));
  }
});

test('webhook', async () => {
  const { invoice } = await pay('4');
  callbacks.length = 0;
  assert.equal((await send(invoice, 'invoice.paid', {}, 'bad')).status, 401);
  assert.equal((await send(invoice, 'invoice.paid', { metadata: { order: 1 } })).status, 200);
  assert.equal((await send(invoice, 'invoice.expired', { status: 'expired' })).status, 200);
  assert.equal(callbacks.length, 0);

  for (const changes of [{ invoice_amount: '1' }, { invoice_currency: 'USD' }, { status: 'under_review' }]) await send(invoice, 'invoice.paid', changes);
  await send(invoice, 'invoice.partial', { status: 'partially_paid' });
  assert.deepEqual(callbacks.map(({ x_result }) => x_result), Array(4).fill('pending'));

  jumpsellerStatus = 302;
  assert.equal((await send(invoice, 'invoice.paid')).status, 503);
  jumpsellerStatus = 200;
  callbacks.length = 0;
  const answers = await Promise.all([send(invoice, 'invoice.paid'), send(invoice, 'invoice.paid')]);
  assert.deepEqual(answers.map(({ status }) => status), [200, 200]);
  await send({ ...invoice, id: 'older' }, 'invoice.partial');
  assert.deepEqual(callbacks.map(({ x_result }) => x_result), ['completed']);
});
