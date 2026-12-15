import { afterAll, beforeAll, expect, it } from 'vitest';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { exportJWK, FlattenedSign, generateKeyPair, SignJWT } from 'jose';

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'renovax-saleor-'));
process.env.APL_FILE = path.join(dir, 'apl.json');
process.env.CONFIG_FILE = path.join(dir, 'config.json');
const { app } = createRequire(import.meta.url)('../server.js');

const refunds = [];
let servers, base, peer, saleorApiUrl, privateKey, jwk;

// One local server plays both Saleor (GraphQL and public keys) and RENOVAX.
const fake = http.createServer(async (req, res) => {
  let body = '';
  for await (const chunk of req) body += chunk;
  let answer = {};
  if (req.url === '/.well-known/jwks.json') answer = { keys: [jwk] };
  else if (req.url === '/graphql/') {
    if (req.headers.authorization !== 'Bearer app-token') res.statusCode = 403;
    answer = { data: { app: { id: 'APP' }, transactionEventReport: { errors: [] } } };
  } else if (req.url.endsWith('/refund')) { refunds.push(JSON.parse(body)); answer = { status: 'success', provider_refund_id: `re${refunds.length}` }; }
  else if (req.url.includes('/invoices/')) answer = { id: 'inv', amount: '50.00', currency: 'USD', status: 'confirmed' };
  res.setHeader('Content-Type', 'application/json');
  res.end(JSON.stringify(answer));
});
const listen = (server) => new Promise((ready) => server.listen(0, '127.0.0.1', () => ready(`http://127.0.0.1:${server.address().port}`)));
const send = async (route, data, headers = {}) => {
  const res = await fetch(base + route, { method: 'POST', body: JSON.stringify(data), headers: { 'Content-Type': 'application/json', ...headers } });
  return { status: res.status, body: await res.json() };
};
const dashboardToken = (claims) => new SignJWT({ app: 'APP', user_permissions: ['HANDLE_PAYMENTS'], ...claims })
  .setProtectedHeader({ alg: 'RS256', kid: 'k' }).setExpirationTime('5m').sign(privateKey);
// Saleor signs the raw body, detached (RFC 7797).
const fromSaleor = async (route, data, signed = data) => {
  const jws = await new FlattenedSign(Buffer.from(JSON.stringify(signed)))
    .setProtectedHeader({ alg: 'RS256', kid: 'k', b64: false, crit: ['b64'] }).sign(privateKey);
  return send(`/api/webhooks/saleor/${route}`, data, { 'Saleor-Api-Url': saleorApiUrl, 'Saleor-Signature': `${jws.protected}..${jws.signature}` });
};
const refund = (amount) => fromSaleor('transaction-refund-requested', { transaction: { pspReference: 'inv' }, action: { amount } });
const callback = (event) => {
  const body = { status: 'confirmed', invoice_id: 'inv', invoice_amount: '50.00', metadata: { saleor_api_url: saleorApiUrl, saleor_transaction_id: 't' }, ...event };
  return send('/api/webhooks/renovax', body, { 'X-Renovax-Signature': 'sha256=' + crypto.createHmac('sha256', 'rnx').update(JSON.stringify(body)).digest('hex') });
};

beforeAll(async () => {
  const keys = await generateKeyPair('RS256');
  privateKey = keys.privateKey;
  jwk = { ...await exportJWK(keys.publicKey), kid: 'k', alg: 'RS256' };
  servers = [fake, http.createServer(app)];
  [peer, base] = await Promise.all(servers.map(listen));
  saleorApiUrl = `${peer}/graphql/`;
});
afterAll(() => { servers.forEach((server) => server.close()); fs.rmSync(dir, { recursive: true }); });

it('registers only a token that the Saleor recognizes', async () => {
  const headers = { 'Saleor-Api-Url': saleorApiUrl };
  expect((await send('/api/register', { auth_token: 'forged' }, headers)).status).toBe(401);
  expect((await send('/api/register', { auth_token: 'x' }, { 'Saleor-Api-Url': 'not a url' })).status).toBe(401);
  expect((await send('/api/register', { auth_token: 'app-token' }, headers)).status).toBe(200);
});

it('saves the credentials only for a Dashboard user who can handle payments', async () => {
  const config = { saleorApiUrl, renovaxApiBase: peer, renovaxBearerToken: 'b', renovaxWebhookSecret: 'rnx' };
  const save = async (claims) => (await send('/api/configuration', config, { 'Authorization-Bearer': claims ? await dashboardToken(claims) : 'x' })).status;
  expect(await save(null)).toBe(401);
  expect(await save({ user_permissions: [] })).toBe(401);
  expect(await save({ app: 'OTHER' })).toBe(401);
  expect(await save({})).toBe(200);
});

it('accepts the detached signature of Saleor and rejects a changed body', async () => {
  expect((await fromSaleor('transaction-process-session', { transaction: { pspReference: 'inv' }, action: { amount: 50 } })).body.result).toBe('CHARGE_SUCCESS');
  expect((await fromSaleor('transaction-process-session', { changed: true }, { changed: false })).status).toBe(401);
});

it('refunds in the currency received', async () => {
  expect((await refund(10)).body.result).toBe('REFUND_FAILURE');
  await callback({ event_type: 'invoice.paid', currency: 'USDT' });
  expect((await refund(10)).body.result).toBe('REFUND_FAILURE');
  await callback({ event_type: 'invoice.paid', currency: 'USD' });
  expect((await refund(10)).body).toMatchObject({ result: 'REFUND_SUCCESS', pspReference: 're1' });
  expect((await refund(50)).body).toMatchObject({ result: 'REFUND_SUCCESS', pspReference: 'inv' });
  expect(refunds.map((r) => r.amount)).toEqual(['10', undefined]);
});

it('ignores unrelated invoices and asks to retry for an unknown store', async () => {
  expect((await callback({ event_type: 'invoice.paid', metadata: {} })).status).toBe(200);
  expect((await callback({ event_type: 'invoice.paid', metadata: { saleor_api_url: 'https://other.test' } })).status).toBe(503);
});
