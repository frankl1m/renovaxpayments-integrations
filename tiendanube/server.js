/**
 * RENOVAX Payments — Tiendanube / Nuvemshop app.
 *
 * Endpoints:
 *   GET  /install                      start the installation (OAuth)
 *   GET  /oauth/callback               save the store token and create the payment provider
 *   GET  /static/checkout.js           payment option shown in the checkout
 *   POST /payments                     the platform asks for a payment (RSA signature) -> redirect_url
 *   POST /refunds                      the platform asks for a full refund (key of the invoice in the URL)
 *   POST /webhooks/renovax             RENOVAX Payments -> us (HMAC)
 *   POST /webhooks/tiendanube/:topic   the three mandatory privacy webhooks (HMAC)
 *   GET  /healthz
 *
 * One service serves one RENOVAX merchant: only the stores in TIENDANUBE_STORES may install it.
 */

require('dotenv').config();
const crypto  = require('node:crypto');
const fs      = require('node:fs');
const path    = require('node:path');
const express = require('express');
const { RenovaxClient } = require('./lib/renovax');
const { buyerFields }   = require('./lib/buyer');
const { JsonStore }     = require('./lib/store');
const { TiendanubeClient, exchangeCode, sameText, verifyPaymentRequest, verifyWebhook } = require('./lib/tiendanube');

const {
  APP_URL, RENOVAX_API_BASE, RENOVAX_BEARER_TOKEN, RENOVAX_WEBHOOK_SECRET,
  TIENDANUBE_APP_ID, TIENDANUBE_CLIENT_SECRET, TIENDANUBE_STORES, TIENDANUBE_PUBLIC_KEY_FILE,
  TIENDANUBE_USER_AGENT, PROVIDER_TAX_ID,
  PORT = 3000,
  INVOICE_TTL_MINUTES = '15',
  DATA_FILE = path.join(__dirname, '.data.json'),
} = process.env;

for (const name of ['APP_URL', 'RENOVAX_BEARER_TOKEN', 'RENOVAX_WEBHOOK_SECRET', 'TIENDANUBE_APP_ID', 'TIENDANUBE_CLIENT_SECRET',
  'TIENDANUBE_STORES', 'TIENDANUBE_PUBLIC_KEY_FILE', 'TIENDANUBE_USER_AGENT']) {
  if (!process.env[name]) throw new Error(`Missing ${name}: see .env.example`);
}

const stores    = TIENDANUBE_STORES.split(',').map((id) => id.trim());
const publicKey = fs.readFileSync(TIENDANUBE_PUBLIC_KEY_FILE, 'utf8');
const renovax   = new RenovaxClient({ apiBase: RENOVAX_API_BASE, token: RENOVAX_BEARER_TOKEN });
const store     = new JsonStore(DATA_FILE); // store:<id> = token and provider; invoice:<id> = transaction
const app       = express();

app.use('/static', express.static(path.join(__dirname, 'static')));
app.use(express.raw({ type: '*/*', limit: '2mb' }));
// Without a body express leaves an object here, which the signature functions reject with an exception.
app.use((req, _res, next) => { if (!Buffer.isBuffer(req.body)) req.body = Buffer.alloc(0); next(); });

const route = (handler) => (req, res, next) => handler(req, res).catch(next);

function tiendanube(storeId) {
  const install = store.get(`store:${storeId}`);
  if (!install) throw new Error(`Store ${storeId} has not installed the app`);
  return { providerId: install.providerId, api: new TiendanubeClient({ storeId, token: install.token, userAgent: TIENDANUBE_USER_AGENT }) };
}

// The platform has no idempotency key for transactions: work on one invoice runs one task at a time.
const queues = new Map();
function inOrder(invoiceId, task) {
  const run = (queues.get(invoiceId) || Promise.resolve()).catch(() => {}).then(task);
  queues.set(invoiceId, run);
  run.catch(() => {}).finally(() => { if (queues.get(invoiceId) === run) queues.delete(invoiceId); });
  return run;
}

const refundKey = (invoiceId) => crypto.createHmac('sha256', TIENDANUBE_CLIENT_SECRET).update(`refund:${invoiceId}`).digest('hex');

/** Tells Tiendanube the state of an invoice once. The first report creates the transaction, the rest add events to it. */
async function report({ invoiceId, storeId, orderId, attemptId, amount, currency, type = 'sale', status }) {
  const key   = `invoice:${invoiceId}`;
  const known = store.get(key);
  const state = `${type}:${status}`;
  if (known?.state === state || known?.state === 'refund:success' || (known?.state === 'sale:success' && type === 'sale')) return;

  const { api, providerId } = tiendanube(storeId);
  const event = { type, status, amount: { value: Number(amount).toFixed(2), currency }, happened_at: new Date().toISOString() };
  if (status === 'failure') event.failure_code = 'payment_processing_error';

  if (known) {
    await api.createEvent(orderId, known.transactionId, event);
    store.set(key, { ...known, state });
    return;
  }
  const transaction = await api.createTransaction(orderId, {
    payment_provider_id: providerId,
    payment_attempt_id:  attemptId,
    ...(PROVIDER_TAX_ID && { payment_provider_tax_id: PROVIDER_TAX_ID }),
    payment_method: { type: 'wallet' },
    info: { external_id: invoiceId, refund_url: `${APP_URL}/refunds?invoice=${invoiceId}&key=${refundKey(invoiceId)}`, supports_partial_refund: false },
    first_event: event,
  });
  store.set(key, { storeId, transactionId: transaction.id, state });
}

app.get('/healthz', (_req, res) => res.json({ ok: true }));

// ---------- Installation ----------

app.get('/install', (_req, res) => {
  const state = crypto.randomBytes(16).toString('hex');
  res.cookie('rnx_state', state, { httpOnly: true, secure: true, sameSite: 'lax', maxAge: 10 * 60 * 1000 });
  res.redirect(`https://www.tiendanube.com/apps/${encodeURIComponent(TIENDANUBE_APP_ID)}/authorize?state=${state}`);
});

app.get('/oauth/callback', route(async (req, res) => {
  const cookie = /(?:^|;\s*)rnx_state=([a-f0-9]+)/.exec(req.get('Cookie') || '')?.[1];
  // An installation started from the Tiendanube panel brings no state: start it again from here.
  if (!cookie || !sameText(cookie, req.query.state)) return res.redirect('/install');

  const { storeId, token } = await exchangeCode({
    appId: TIENDANUBE_APP_ID, secret: TIENDANUBE_CLIENT_SECRET, code: String(req.query.code || ''), userAgent: TIENDANUBE_USER_AGENT });
  if (!stores.includes(storeId)) return res.status(403).send(`Store ${storeId} is not in TIENDANUBE_STORES.`);

  const previous = store.get(`store:${storeId}`);
  store.set(`store:${storeId}`, { ...previous, token });
  const countries = ['AR', 'BR', 'CL', 'CO', 'MX'];
  const provider = {
    name:        'RENOVAX Payments',
    public_name: 'RENOVAX Payments',
    description: 'Crypto, card, PayPal, PIX and more through the RENOVAX Payments hosted checkout.',
    logo_urls:   { '400x120': `${APP_URL}/static/logo-400x120.png`, '160x100': `${APP_URL}/static/logo-160x100.png` },
    supported_currencies:      ['ARS', 'BRL', 'CLP', 'COP', 'MXN', 'USD'],
    supported_payment_methods: [{ payment_method_type: 'wallet', payment_methods: ['wallet'] }],
    checkout_js_url: `${APP_URL}/static/checkout.js`,
    checkout_payment_options: [{
      id: 'renovax_redirect', name: 'RENOVAX Payments', description: 'Crypto, card, PayPal, PIX and more',
      logo_url: `${APP_URL}/static/logo-160x100.png`, supported_billing_countries: countries,
      supported_payment_method_types: ['wallet'], integration_type: 'redirect',
    }],
    support_url: 'https://payments.renovax.net/support',
    enabled: true,
  };
  const { api } = tiendanube(storeId);
  if (previous?.providerId) {
    await api.request('PUT', `/payment_providers/${previous.providerId}`, provider);
  } else {
    const { id } = await api.request('POST', '/payment_providers', provider);
    store.set(`store:${storeId}`, { token, providerId: id });
  }
  res.send('RENOVAX Payments is installed. Activate it in your store: Settings > Payment methods.');
}));

// ---------- Payment ----------

const httpsUrl = (value) => { try { return new URL(value).protocol === 'https:' ? value : undefined; } catch { return undefined; } };
const joined   = (...parts) => parts.filter(Boolean).join(' ');
const apiAddress = (a) => a && ({
  first_name: a.first_name, last_name: a.last_name, phone: a.phone,
  address_line1: joined(a.address || a.street, a.number), address_line2: joined(a.floor, a.locality),
  city: a.city, state: a.state || a.province, postal_code: a.zipcode || a.zip_code, country: a.country,
});

app.post('/payments', route(async (req, res) => {
  const signed = verifyPaymentRequest({ url: APP_URL + '/payments', rawBody: req.body,
    timestamp: req.get('X-Timestamp'), signature: req.get('X-Signature'), publicKey });
  if (!signed) return res.status(401).json({ status: 401, message: 'payment_processing_error' });

  // Total, currency and cart come from the platform, signed. Only `extra` was written by the browser.
  const data    = JSON.parse(req.body.toString('utf8'));
  const storeId = String(data.store_id);
  const payment = { storeId, orderId: String(data.cartId), attemptId: data.payment?.attemptId,
    amount: Number(data.prices?.total).toFixed(2), currency: data.prices?.currency };
  if (!store.get(`store:${storeId}`) || !data.cartId || !payment.attemptId || !(payment.amount > 0) || !payment.currency) {
    return res.status(422).json({ status: 422, message: 'payment_processing_error' });
  }

  let invoice;
  try {
    invoice = await renovax.payableInvoice({
      amount:             payment.amount,
      currency:           payment.currency,
      client_remote_id:   `${storeId}-${data.cartId}-${payment.attemptId}`,
      success_url:        httpsUrl(data.extra?.callbackUrls?.success),
      cancel_url:         httpsUrl(data.extra?.callbackUrls?.cancel),
      expires_in_minutes: Math.max(1, Math.min(1440, parseInt(INVOICE_TTL_MINUTES, 10) || 15)),
      ...buyerFields(data.customer?.email, apiAddress(data.billing_address), apiAddress(data.shipping_address)),
      metadata: { tiendanube_store_id: storeId, tiendanube_order_id: payment.orderId, tiendanube_attempt_id: payment.attemptId },
    });
  } catch (err) {
    console.error('[renovax] create invoice failed', err);
    return res.status(422).json({ status: 422, message: 'payment_processing_error' });
  }
  res.status(201).json({ redirect_url: invoice.pay_url });

  // If this fails, the webhook creates the transaction when the customer pays.
  inOrder(invoice.id, () => report({ invoiceId: invoice.id, ...payment, status: 'pending' }))
    .catch((err) => console.error('[tiendanube] pending transaction failed', err.message));
}));

app.post('/webhooks/renovax', route(async (req, res) => {
  const signature = (req.get('X-Renovax-Signature') || '').replace(/^sha256=/, '');
  if (!verifyWebhook(req.body, signature, RENOVAX_WEBHOOK_SECRET)) return res.status(401).json({ error: 'invalid_signature' });

  let event;
  try { event = JSON.parse(req.body.toString('utf8')); } catch { return res.status(400).json({ error: 'invalid_json' }); }
  const meta = event.metadata || {};
  if (!meta.tiendanube_order_id) return res.json({ ok: true, ignored: 'unrelated_invoice' });

  const common = { invoiceId: event.invoice_id, storeId: meta.tiendanube_store_id, orderId: meta.tiendanube_order_id,
    attemptId: meta.tiendanube_attempt_id, amount: event.invoice_amount, currency: event.invoice_currency };
  const paid   = ['invoice.paid', 'invoice.overpaid'].includes(event.event_type) && event.status === 'confirmed';
  const failed = ['invoice.expired', 'invoice.failed', 'invoice.voided'].includes(event.event_type);
  try {
    await inOrder(event.invoice_id, async () => {
      const known = store.get(`invoice:${event.invoice_id}`);
      if (paid) await report({ ...common, status: 'success' });
      else if (event.event_type === 'invoice.refunded' && known) await report({ ...common, type: 'refund', status: 'success' });
      // With part of the money received the transaction stays pending, for the merchant to decide.
      else if (failed && known && !event.partial) await report({ ...common, status: 'failure' });
      else console.log(`[renovax] ${event.event_type} of invoice ${event.invoice_id} (order ${common.orderId}): no action`);
    });
    return res.json({ ok: true });
  } catch (err) {
    console.error('[tiendanube] report failed', err.message);
    return res.status(503).json({ error: 'tiendanube_unavailable' }); // RENOVAX retries a 503 for days
  }
}));

// ---------- Refunds ----------

app.post('/refunds', route(async (req, res) => {
  const invoiceId = String(req.query.invoice || '');
  if (!sameText(refundKey(invoiceId), req.query.key)) return res.status(401).json({ error_code: 'refund_rejected' });

  const rejected = (reason) => { console.error(`[renovax] refund of ${invoiceId} rejected: ${reason}`); res.status(422).json({ error_code: 'refund_rejected' }); };
  let data;
  try { data = JSON.parse(req.body.toString('utf8')); } catch { return rejected('invalid JSON'); }

  await inOrder(invoiceId, async () => {
    const key   = `invoice:${invoiceId}`;
    const known = store.get(key);
    if (!known || known.transactionId !== data.transaction_id) return rejected('unknown transaction');
    const invoice = await renovax.getInvoice(invoiceId);
    if (Number(data.amount?.value) < Number(invoice.amount) - 0.005) return rejected('partial refund');
    // A repeated request must not refund twice.
    if (!known.refunded) {
      try {
        const refund = await renovax.refundInvoice(invoiceId); // no amount: everything, in the currency received
        if (refund?.status !== 'success') return rejected(refund?.message);
      } catch (err) { return rejected(err.message); }
      store.set(key, { ...known, refunded: true });
    }
    res.status(202).json({});
    const meta = invoice.metadata || {};
    await report({ invoiceId, storeId: meta.tiendanube_store_id, orderId: meta.tiendanube_order_id,
      amount: invoice.amount, currency: invoice.currency, type: 'refund', status: 'success' })
      .catch((err) => console.error('[tiendanube] refund event failed', err.message)); // invoice.refunded reports it again
  });
}));

// ---------- Privacy ----------

app.post('/webhooks/tiendanube/:topic', route(async (req, res) => {
  if (!verifyWebhook(req.body, req.get('x-linkedstore-hmac-sha256'), TIENDANUBE_CLIENT_SECRET)) return res.status(401).end();
  const { store_id: storeId } = JSON.parse(req.body.toString('utf8'));
  switch (req.params.topic) {
    case 'store-redact':
      store.deleteWhere((key, value) => key === `store:${storeId}` || value.storeId === String(storeId));
      break;
    case 'customers-redact':
    case 'customers-data-request':
      // Nothing to delete or send: this service keeps no customer data. RENOVAX Payments keeps the invoices.
      console.log(`[privacy] ${req.params.topic} from store ${storeId}`);
      break;
    default:
      return res.status(404).end();
  }
  return res.json({ ok: true });
}));

app.use((err, _req, res, next) => {
  console.error('[server]', err);
  if (res.headersSent) return next(err);
  return res.status(500).json({ status: 500, message: 'general_internal_error' });
});

if (require.main === module) {
  app.listen(Number(PORT), () => console.log(`RENOVAX Payments Tiendanube app listening on :${PORT}`));
}

module.exports = { app };
