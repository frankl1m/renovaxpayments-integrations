const test = require('node:test');
const assert = require('node:assert/strict');
const { buyerFields } = require('./lib/buyer');

test('buyer data never breaks the API rules', () => {
  const address = { first_name: 'Ana', last_name: 'Núñez', address_line1: 'Calle 1', city: 'Miami', postal_code: '33101', country: 'us' };
  const full = buyerFields(' ana@example.com ', address, { ...address, city: 'é'.repeat(120) });
  assert.equal(full.customer_name, 'Ana Núñez');
  assert.equal(full.customer_email, 'ana@example.com');
  assert.equal(full.billing.country, 'US');
  assert.equal(full.shipping.city.length, 100);

  for (const broken of [{ postal_code: '' }, { country: 'United States' }]) {
    const { billing } = buyerFields('', { ...address, ...broken });
    assert.deepEqual(JSON.parse(JSON.stringify(billing)), { first_name: 'Ana', last_name: 'Núñez' });
  }
  assert.deepEqual(buyerFields('not-an-email', null, undefined), {});
});
