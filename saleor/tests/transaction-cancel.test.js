import { afterEach, expect, it, vi } from 'vitest';
import cancel from '../webhooks/transaction-cancel.js';

const request = {
  event: { transaction: { pspReference: 'invoice-id' } },
  config: { renovaxApiBase: 'https://payments.test', renovaxBearerToken: 'test' },
};
afterEach(() => vi.unstubAllGlobals());

it('leaves a pending payment link open', async () => {
  const fetch = vi.fn().mockResolvedValue(Response.json({ status: 'pending' }));
  vi.stubGlobal('fetch', fetch);
  expect((await cancel(request)).result).toBe('CANCEL_FAILURE');
  expect(fetch).toHaveBeenCalledTimes(1);
});

it('voids an authorization via the merchant route', async () => {
  const fetch = vi.fn().mockResolvedValueOnce(Response.json({ status: 'authorized' }))
    .mockResolvedValueOnce(Response.json({ status: 'voided' }));
  vi.stubGlobal('fetch', fetch);
  expect((await cancel(request)).result).toBe('CANCEL_SUCCESS');
  expect(fetch.mock.calls[1][0]).toBe('https://payments.test/api/v1/merchant/invoices/invoice-id/void');
  expect(fetch.mock.calls[1][1].method).toBe('POST');
});
