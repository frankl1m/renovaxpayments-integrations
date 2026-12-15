import { it, expect, vi, afterEach } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const initialize = require('../webhooks/transaction-initialize.js');
const { buildManifest } = require('../lib/manifest.js');

afterEach(() => vi.unstubAllGlobals());

const address = {
  firstName: 'Ana', lastName: 'Núñez', phone: '', streetAddress1: 'Calle 1', streetAddress2: '',
  city: 'Miami', countryArea: 'FL', postalCode: '33101', country: { code: 'US' },
};

async function sentInvoice(source) {
  const fetch = vi.fn(async () => Response.json({ id: 'inv', pay_url: 'https://pay.example.com' }));
  vi.stubGlobal('fetch', fetch);
  await initialize({
    event: { action: { amount: 10, currency: 'USD' }, transaction: { id: 't' }, sourceObject: { id: 's', ...source } },
    config: { renovaxApiBase: 'https://api.example.com', renovaxBearerToken: 'x' },
    saleorApiUrl: 'https://shop.example.com/graphql/',
  });
  return JSON.parse(fetch.mock.calls[0][1].body);
}

it('sends the buyer, billing and shipping', async () => {
  const body = await sentInvoice({ email: 'ana@example.com', billingAddress: address, shippingAddress: address });
  expect(body).toMatchObject({ customer_name: 'Ana Núñez', customer_email: 'ana@example.com' });
  expect(body.billing).toEqual({
    first_name: 'Ana', last_name: 'Núñez', address_line1: 'Calle 1', city: 'Miami', state: 'FL', postal_code: '33101', country: 'US',
  });
  expect(body.shipping).toEqual(body.billing);
});

it('drops an incomplete address and a missing one', async () => {
  const body = await sentInvoice({ email: 'bad', billingAddress: { ...address, postalCode: '' }, shippingAddress: null });
  expect(body.billing).toEqual({ first_name: 'Ana', last_name: 'Núñez' });
  expect(body).not.toHaveProperty('shipping');
  expect(body).not.toHaveProperty('customer_email');
});

it('asks Saleor for both addresses on checkouts and orders', () => {
  const { query } = buildManifest({ appUrl: 'https://a' }).webhooks.find(w => w.name === 'TRANSACTION_INITIALIZE_SESSION');
  expect(query.match(/billingAddress \{/g)).toHaveLength(2);
  expect(query.match(/shippingAddress \{/g)).toHaveLength(2);
  expect(query.split('{').length).toBe(query.split('}').length);
});
