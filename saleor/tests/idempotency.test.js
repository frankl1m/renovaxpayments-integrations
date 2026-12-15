import { describe, it, expect, vi } from 'vitest';
import crypto from 'node:crypto';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { isDuplicate, verifyHmac } = require('../webhooks/renovax-callback.js');

describe('isDuplicate', () => {
  it('returns false for null/undefined ids', () => {
    expect(isDuplicate(null)).toBe(false);
    expect(isDuplicate(undefined)).toBe(false);
  });
  it('does not acknowledge an event before processing succeeds', () => {
    const id = 'evt_' + Math.random();
    expect(isDuplicate(id)).toBe(false);
    expect(isDuplicate(id)).toBe(false);
  });
});

describe('verifyHmac', () => {
  const secret = 'whsec_test';
  const body   = Buffer.from('{"event_type":"invoice.paid","id":"inv_1"}');
  const sig    = crypto.createHmac('sha256', secret).update(body).digest('hex');

  it('accepts valid signature', () => {
    expect(verifyHmac(secret, body, sig)).toBe(true);
  });
  it('accepts sha256= prefix', () => {
    expect(verifyHmac(secret, body, `sha256=${sig}`)).toBe(true);
  });
  it('rejects wrong signature', () => {
    expect(verifyHmac(secret, body, 'a'.repeat(64))).toBe(false);
  });
  it('rejects missing secret or header', () => {
    expect(verifyHmac('', body, sig)).toBe(false);
    expect(verifyHmac(secret, body, '')).toBe(false);
  });
});

it('retries a rejected report and acknowledges the event after Saleor accepts it', async () => {
  const { handleRenovaxWebhook } = require('../webhooks/renovax-callback.js');
  const body = Buffer.from(JSON.stringify({ event_type: 'invoice.paid', status: 'confirmed', invoice_id: 'inv', invoice_amount: '10',
    metadata: { saleor_api_url: 'https://store.test/graphql', saleor_transaction_id: 'saleor-id' } }));
  const headers = {
    'X-Renovax-Signature': crypto.createHmac('sha256', 'secret').update(body).digest('hex'),
    'X-Renovax-Event-Id': 'retry-case', 'X-Renovax-Event-Type': 'invoice.paid',
  };
  const req = { body, get: (key) => headers[key] };
  const res = { status: vi.fn().mockReturnThis(), json: vi.fn() };
  const stores = { apl: { get: async () => ({ token: 'fake' }) },
    configStore: { get: async () => ({ renovaxWebhookSecret: 'secret' }), set: async () => {} } };
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json({ data: { transactionEventReport: { errors: [{ message: 'Unavailable' }] } } }))
    .mockResolvedValueOnce(Response.json({ data: { transactionEventReport: { errors: [] } } }));
  vi.stubGlobal('fetch', fetch);
  try {
    await handleRenovaxWebhook(req, res, stores);
    expect(res.status).toHaveBeenCalledWith(503);
    expect(isDuplicate('retry-case')).toBe(false);
    await handleRenovaxWebhook(req, res, stores);
    await handleRenovaxWebhook(req, res, stores);
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(res.json).toHaveBeenLastCalledWith({ ok: true, duplicate: true });
  } finally { vi.unstubAllGlobals(); }
});
