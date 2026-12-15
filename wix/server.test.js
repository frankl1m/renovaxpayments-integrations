const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test, after, before } = require('node:test');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'renovax-wix-'));
const { publicKey, privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
Object.assign(process.env, { RENOVAX_API_BASE: 'https://renovax.test', RENOVAX_BEARER_TOKEN: 'token', RENOVAX_WEBHOOK_SECRET: 'rnx',
  WIX_PUBLIC_KEY: publicKey.export({ type: 'spki', format: 'pem' }), DATA_FILE: path.join(dir, 'data.json') });
const { app } = require('./server');
const http = globalThis.fetch;
const refunds = [];
let server, base;

globalThis.fetch = async (url, init) => {
  if (url.includes('wixapis.com')) return Response.json({ access_token: 'wix' });
  if (url.endsWith('/refund')) { refunds.push(JSON.parse(init.body)); return Response.json({ status: 'success', provider_refund_id: `re${refunds.length}` }); }
  return Response.json({ id: 'inv', amount: '50.00', currency: 'USD', status: 'confirmed' });
};

const jws = (data) => {
  const input = [{ alg: 'RS256' }, data].map((part) => Buffer.from(JSON.stringify(part)).toString('base64url')).join('.');
  return `${input}.${crypto.sign('RSA-SHA256', Buffer.from(input), privateKey).toString('base64url')}`;
};
const refund = async (wixRefundId, refundAmount) =>
  (await http(`${base}/v1/refund-transaction`, { method: 'POST', body: jws({ wixRefundId, refundAmount, pluginTransactionId: 'inv' }) })).json();
const paid = (currency) => {
  const body = JSON.stringify({ event_type: 'invoice.paid', status: 'confirmed', invoice_id: 'inv', currency, metadata: { wix_transaction_id: 'w' } });
  return http(`${base}/webhooks/renovax`, { method: 'POST', body, headers: { 'Content-Type': 'application/json',
    'X-Renovax-Signature': 'sha256=' + crypto.createHmac('sha256', 'rnx').update(body).digest('hex') } });
};

before(() => new Promise((ready) => { server = app.listen(0, () => { base = `http://127.0.0.1:${server.address().port}`; ready(); }); }));
after(() => { server.close(); fs.rmSync(dir, { recursive: true }); });

test('a webhook without a valid signature or body is rejected without stopping the server', async () => {
  for (const body of ['{}', undefined]) {
    assert.equal((await http(`${base}/webhooks/renovax`, { method: 'POST', body, headers: { 'X-Renovax-Signature': 'x' } })).status, 401);
  }
});

test('a full refund sends no amount and a repeated request refunds once', async () => {
  const [a, b] = await Promise.all([refund('full', 5000), refund('full', 5000)]);
  assert.deepEqual([a.pluginRefundId, b.pluginRefundId, (await refund('full', 5000)).pluginRefundId], ['re1', 're1', 're1']);
  assert.equal(refunds.length, 1);
  assert.equal('amount' in refunds[0], false);
});

test('a partial refund needs the payment in the order currency', async () => {
  assert.match((await refund('p1', 1000)).errorMessage, /partial refund/);
  assert.equal((await paid('USDT')).status, 200);
  assert.match((await refund('p1', 1000)).errorMessage, /partial refund/);
  await paid('USD');
  assert.equal((await refund('p1', 1000)).pluginRefundId, 're2');
  assert.equal(refunds[1].amount, '10.00');
});
