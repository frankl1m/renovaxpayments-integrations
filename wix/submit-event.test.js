const test = require('node:test');
const assert = require('node:assert/strict');
const { submitWixEvent } = require('./lib/submit-event');

test('Wix receives the same transaction references on retry', async (t) => {
  let attempts = 0;
  const event = { transaction: { wixTransactionId: 'wix-payment', pluginTransactionId: 'invoice' } };
  t.mock.method(global, 'fetch', async (url, options) => {
    if (url.endsWith('/oauth/access')) return Response.json({ access_token: 'test-token' });
    assert.equal(options.headers.Authorization, 'test-token');
    assert.deepEqual(JSON.parse(options.body), { event });
    return new Response('{}', { status: ++attempts === 1 ? 503 : 200 });
  });
  await assert.rejects(submitWixEvent(event), /503/);
  await submitWixEvent(event);
  assert.equal(attempts, 2);
});
