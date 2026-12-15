/**
 * RENOVAX Payments — payment method for Ecwid by Lightspeed.
 *
 *   POST /pay               paymentUrl of the app: Ecwid sends the customer here with the encrypted order
 *   GET  /return/:key       back from the RENOVAX Payments checkout
 *   GET  /cancel/:key       the customer left without paying
 *   POST /webhooks/renovax  RENOVAX Payments events, which update the order in Ecwid
 *
 * Protocol: https://docs.ecwid.com/guides/payments/process-online-payment-requests
 */
require('dotenv').config();
const crypto = require('node:crypto');
const path = require('node:path');
const express = require('express');
const { RenovaxClient, verifyWebhook, oneAtATime } = require('./lib/renovax');
const { decodePayload } = require('./lib/payload');
const { buyerFields } = require('./lib/buyer');
const { JsonStore } = require('./lib/store');

const {
  PUBLIC_URL, RENOVAX_API_BASE, RENOVAX_BEARER_TOKEN, RENOVAX_WEBHOOK_SECRET,
  ECWID_STORE_ID, ECWID_CLIENT_SECRET, ECWID_ACCESS_TOKEN, ECWID_API_BASE = 'https://app.ecwid.com',
  INVOICE_TTL_MINUTES, PORT = 3000, DATA_FILE = path.join(__dirname, '.data.json'),
} = process.env;
for (const name of ['PUBLIC_URL', 'RENOVAX_BEARER_TOKEN', 'RENOVAX_WEBHOOK_SECRET', 'ECWID_STORE_ID', 'ECWID_CLIENT_SECRET', 'ECWID_ACCESS_TOKEN']) {
  if (!process.env[name]) throw new Error(`${name} is not configured`);
}

const renovax = new RenovaxClient({ apiBase: RENOVAX_API_BASE, token: RENOVAX_BEARER_TOKEN, userAgent: 'RenovaxEcwid/1.0' });
const store = new JsonStore(DATA_FILE); // current invoice of each payment request
const app = express();

const page = (res, status, text) =>
  res.status(status).type('html').send(`<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>RENOVAX Payments</title><p style="font:18px system-ui;margin:20vh auto;max-width:30em;padding:1em;text-align:center">${text}</p>`);

function address(person) {
  if (!person) return undefined;
  const [line1, ...rest] = String(person.street || '').split('\n');
  const [first, ...last] = String(person.name || '').trim().split(/\s+/);
  return {
    first_name: person.firstName || first,
    last_name: person.lastName || last.join(' '),
    phone: person.phone,
    address_line1: line1,
    address_line2: rest.join(' '),
    city: person.city,
    state: person.stateOrProvinceCode || person.stateOrProvinceName,
    postal_code: person.postalCode,
    country: person.countryCode,
  };
}

app.get('/healthz', (_req, res) => res.json({ ok: true }));

app.post('/pay', express.urlencoded({ extended: false, limit: '5mb' }), async (req, res) => {
  let request;
  try { request = decodePayload(req.body?.enc_data, ECWID_CLIENT_SECRET); } catch { request = null; }
  const order = request?.cart?.order;
  if (!order?.referenceTransactionId || String(request.storeId) !== ECWID_STORE_ID) {
    return page(res, 401, 'Solicitud no válida.<br>Invalid request.');
  }

  const transaction = String(order.referenceTransactionId);
  const key = crypto.createHmac('sha256', ECWID_CLIENT_SECRET).update(transaction).digest('hex').slice(0, 32);
  try {
    const invoice = await renovax.payableInvoice({
      amount: String(order.total),
      currency: request.cart.currency,
      client_remote_id: `ecwid-${ECWID_STORE_ID}-${transaction}`,
      success_url: `${PUBLIC_URL.replace(/\/+$/, '')}/return/${key}`,
      cancel_url: `${PUBLIC_URL.replace(/\/+$/, '')}/cancel/${key}`,
      expires_in_minutes: Math.max(1, Math.min(1440, parseInt(INVOICE_TTL_MINUTES, 10) || 15)),
      metadata: {
        ecwid_store: ECWID_STORE_ID,
        ecwid_order: String(order.id),
        ecwid_transaction: transaction,
        ecwid_total: String(order.total),
        ecwid_currency: request.cart.currency,
        ecwid_return_url: request.returnUrl,
        ecwid_lang: request.lang,
      },
      // Ecwid leaves out billingPerson when the customer gives a single address.
      ...buyerFields(order.email, address(order.billingPerson || order.shippingPerson), address(order.shippingPerson)),
    });
    store.set(`invoice:${key}`, invoice.id);
    return res.redirect(303, invoice.pay_url);
  } catch (error) {
    console.error(`[renovax] order ${order.id}:`, error.message);
    return res.redirect(303, withError(request.returnUrl, request.lang, 'start'));
  }
});

const ERRORS = {
  start: ['The payment could not be started. Please try again.', 'No se pudo iniciar el pago. Inténtalo de nuevo.'],
  cancel: ['The payment was not completed.', 'El pago no se completó.'],
};
const withError = (url, lang, error) =>
  `${url}${url.includes('?') ? '&' : '?'}errorMsg=${encodeURIComponent(ERRORS[error][String(lang).startsWith('es') ? 1 : 0])}`;

async function ecwid(method, id, body) {
  const response = await fetch(`${ECWID_API_BASE}/api/v3/${ECWID_STORE_ID}/orders/${encodeURIComponent(id)}`, {
    method,
    headers: { Authorization: `Bearer ${ECWID_ACCESS_TOKEN}`, 'Content-Type': 'application/json' },
    body: body && JSON.stringify(body),
    signal: AbortSignal.timeout(10000),
  });
  // Ecwid does not document whether an order can be read before it is paid.
  if (method === 'GET' && response.status === 404) return {};
  if (!response.ok) throw new Error(`Ecwid HTTP ${response.status}`);
  return response.json();
}

/** Records a payment in Ecwid. $invoice: id, amount, currency, status, metadata. */
function record(invoice, full) {
  const { ecwid_order: id, ecwid_transaction: transaction, ecwid_total: total, ecwid_currency: currency } = invoice.metadata;
  return oneAtATime(id, async () => {
    const order = await ecwid('GET', id);
    if (order.externalTransactionId === invoice.id) return; // already recorded; the owner may have refunded it since
    const note = (text) => [order.privateAdminNotes, `RENOVAX Payments: ${text} (${invoice.id})`].filter(Boolean).join('\n');
    const noted = String(order.privateAdminNotes || '').includes(invoice.id);

    if (order.paymentStatus && !['INCOMPLETE', 'AWAITING_PAYMENT'].includes(order.paymentStatus)) {
      if (!noted) await ecwid('PUT', transaction, { privateAdminNotes: note('another payment was received. Refund it if it is not due') });
      return;
    }
    const covers = full && invoice.status === 'confirmed' && invoice.currency === currency
      && Number(invoice.amount) > Number(order.total ?? total) - 0.005; // the order may have changed since
    if (covers) {
      await ecwid('PUT', transaction, { paymentStatus: 'PAID', externalTransactionId: invoice.id });
    } else if (!noted) {
      await ecwid('PUT', transaction, { paymentStatus: 'AWAITING_PAYMENT', privateAdminNotes: note('the payment received does not cover the order. Review it') });
    }
  });
}

const ours = (metadata) => metadata?.ecwid_store === ECWID_STORE_ID && metadata.ecwid_transaction && metadata.ecwid_order;

const back = (cancelled) => async (req, res) => {
  const id = store.get(`invoice:${req.params.key}`);
  if (!id) return page(res, 404, 'Pedido no encontrado. Vuelve a la tienda.<br>Order not found. Go back to the store.');
  try {
    const invoice = await renovax.getInvoice(id);
    const { ecwid_return_url: url, ecwid_lang: lang } = invoice.metadata;
    if (invoice.status === 'confirmed') await record(invoice, true); // Ecwid wants the order updated before the customer returns
    else if (cancelled) return res.redirect(303, withError(url, lang, 'cancel'));
    return res.redirect(303, url);
  } catch (error) {
    console.error('[renovax] return:', error.message);
    return page(res, 502, 'Estamos confirmando tu pago. Recarga la página en unos segundos.<br>We are confirming your payment. Reload the page in a few seconds.');
  }
};
app.get('/return/:key', back(false));
app.get('/cancel/:key', back(true));

app.post('/webhooks/renovax', express.raw({ type: '*/*', limit: '1mb' }), async (req, res) => {
  const event = verifyWebhook(req.body, req.get('X-Renovax-Signature'), RENOVAX_WEBHOOK_SECRET);
  if (!event) return res.status(401).json({ error: 'invalid_signature' });
  if (!ours(event.metadata)) return res.json({ ignored: 'unrelated_invoice' });

  const full = ['invoice.paid', 'invoice.overpaid'].includes(event.event_type);
  // An expired or failed invoice changes nothing: Ecwid keeps the order incomplete until it is paid.
  if (!full && !['invoice.partial', 'invoice.partial_settled'].includes(event.event_type)) return res.json({ ignored: event.event_type });
  try {
    await record({ id: event.invoice_id, amount: event.invoice_amount, currency: event.invoice_currency, status: event.status, metadata: event.metadata }, full);
    return res.json({ ok: true });
  } catch (error) {
    console.error(`[renovax] order ${event.metadata.ecwid_order}:`, error.message);
    return res.status(503).json({ error: 'ecwid_not_updated' }); // RENOVAX Payments sends it again
  }
});

if (require.main === module) {
  app.listen(Number(PORT), () => console.log(`RENOVAX Payments for Ecwid listening on :${PORT}`));
}

module.exports = { app };
