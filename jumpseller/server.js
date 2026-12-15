/**
 * RENOVAX Payments — external payment gateway for Jumpseller.
 *
 *   POST /pay               Jumpseller sends the customer here with the signed order
 *   GET  /return/:key       back from the RENOVAX Payments checkout
 *   GET  /cancel/:key       the customer left without paying
 *   POST /webhooks/renovax  RENOVAX Payments events, forwarded to x_url_callback
 *
 * Protocol: https://jumpseller.com/support/external-payment-gateways/
 */
require('dotenv').config();
const crypto = require('node:crypto');
const path = require('node:path');
const express = require('express');
const { RenovaxClient, verifyWebhook, sameText, oneAtATime } = require('./lib/renovax');
const { sign } = require('./lib/signature');
const { buyerFields } = require('./lib/buyer');
const { JsonStore } = require('./lib/store');

const {
  PUBLIC_URL, RENOVAX_API_BASE, RENOVAX_BEARER_TOKEN, RENOVAX_WEBHOOK_SECRET, JUMPSELLER_KEY, JUMPSELLER_SECRET,
  INVOICE_TTL_MINUTES, PORT = 3000, DATA_FILE = path.join(__dirname, '.data.json'),
} = process.env;
for (const name of ['PUBLIC_URL', 'RENOVAX_BEARER_TOKEN', 'RENOVAX_WEBHOOK_SECRET', 'JUMPSELLER_KEY', 'JUMPSELLER_SECRET']) {
  if (!process.env[name]) throw new Error(`${name} is not configured`);
}

const renovax = new RenovaxClient({ apiBase: RENOVAX_API_BASE, token: RENOVAX_BEARER_TOKEN, userAgent: 'RenovaxJumpseller/1.0' });
const store = new JsonStore(DATA_FILE); // current invoice of each order, and the invoice that paid it
const app = express();

// What Jumpseller wants back unchanged in every response.
const ECHOED = ['x_account_id', 'x_amount', 'x_tax', 'x_shipping', 'x_discount', 'x_currency', 'x_reference'];

function answer(order, result, message) {
  const params = { x_timestamp: new Date().toISOString().slice(0, 19) + 'Z', x_result: result };
  for (const name of ECHOED) if (order[name] !== undefined) params[name] = order[name];
  if (message) params.x_message = message;
  return new URLSearchParams({ ...params, x_signature: sign(params, JUMPSELLER_SECRET) });
}

const withParams = (url, params) => url + (url.includes('?') ? '&' : '?') + params;

const page = (res, status, text) =>
  res.status(status).type('html').send(`<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>RENOVAX Payments</title><p style="font:18px system-ui;margin:20vh auto;max-width:30em;padding:1em;text-align:center">${text}</p>`);

const isPaid = (invoice, order) => invoice.status === 'confirmed' && invoice.currency === order.x_currency
  && Math.abs(Number(invoice.amount) - Number(order.x_amount)) < 0.005;

const address = (body, type) => ({
  first_name: body[`x_customer_${type}_first_name`],
  last_name: body[`x_customer_${type}_last_name`],
  phone: body[`x_customer_${type}_phone`] || body.x_customer_phone,
  address_line1: body[`x_customer_${type}_address1`],
  address_line2: body[`x_customer_${type}_address2`],
  city: body[`x_customer_${type}_city`],
  state: body[`x_customer_${type}_state`],
  postal_code: body[`x_customer_${type}_zip`],
  country: body[`x_customer_${type}_country`],
});

app.get('/healthz', (_req, res) => res.json({ ok: true }));

app.post('/pay', express.urlencoded({ extended: false, limit: '1mb' }), async (req, res) => {
  const body = req.body || {};
  const valid = Object.values(body).every((value) => typeof value === 'string')
    && sameText(body.x_account_id, JUMPSELLER_KEY) && sameText(body.x_signature, sign(body, JUMPSELLER_SECRET));
  if (!valid) return page(res, 401, 'Solicitud no válida.<br>Invalid request.');

  // Two stores can have the same order number: the callback URL tells them apart.
  const key = crypto.createHmac('sha256', JUMPSELLER_SECRET).update(body.x_url_callback || '').digest('hex').slice(0, 32);
  const order = {};
  for (const name of [...ECHOED, 'x_url_callback', 'x_url_complete', 'x_url_cancel']) if (body[name] !== undefined) order[name] = body[name];
  try {
    const invoice = await renovax.payableInvoice({
      amount: body.x_amount,
      currency: body.x_currency,
      client_remote_id: `js-${body.x_reference}-${key.slice(0, 12)}`,
      success_url: `${PUBLIC_URL.replace(/\/+$/, '')}/return/${key}`,
      cancel_url: `${PUBLIC_URL.replace(/\/+$/, '')}/cancel/${key}`,
      expires_in_minutes: Math.max(1, Math.min(1440, parseInt(INVOICE_TTL_MINUTES, 10) || 15)),
      metadata: { jumpseller_key: key, jumpseller_order: order },
      ...buyerFields(body.x_customer_email, address(body, 'billing'), address(body, 'shipping')),
    });
    store.set(`invoice:${key}`, invoice.id);
    return res.redirect(303, invoice.pay_url);
  } catch (error) {
    console.error(`[renovax] order ${body.x_reference}:`, error.message);
    return page(res, 502, 'No se pudo iniciar el pago. Vuelve a la tienda e inténtalo de nuevo.<br>The payment could not be started. Go back to the store and try again.');
  }
});

/** Sends the customer back; only a paid invoice gets "completed". */
const back = (cancelled) => async (req, res) => {
  const id = store.get(`invoice:${req.params.key}`);
  if (!id) return page(res, 404, 'Pedido no encontrado. Vuelve a la tienda.<br>Order not found. Go back to the store.');
  try {
    const invoice = await renovax.getInvoice(id);
    const order = invoice.metadata.jumpseller_order;
    if (isPaid(invoice, order)) return res.redirect(303, withParams(order.x_url_complete, answer(order, 'completed')));
    if (cancelled) return res.redirect(303, withParams(order.x_url_cancel, answer(order, 'failed'))); // there it only means "try again"
    return res.redirect(303, withParams(order.x_url_complete, answer(order, 'pending')));
  } catch (error) {
    console.error('[renovax] return:', error.message);
    return page(res, 502, 'Estamos confirmando tu pago. Recarga la página en unos segundos.<br>We are confirming your payment. Reload the page in a few seconds.');
  }
};
app.get('/return/:key', back(false));
app.get('/cancel/:key', back(true));

async function notify(order, result, message) {
  const response = await fetch(order.x_url_callback, {
    method: 'POST',
    body: answer(order, result, message),
    redirect: 'manual', // a redirect would turn the POST into a GET, and its 200 would look like success
    signal: AbortSignal.timeout(10000),
  });
  if (response.status !== 200) throw new Error(`Jumpseller HTTP ${response.status}`);
}

app.post('/webhooks/renovax', express.raw({ type: '*/*', limit: '1mb' }), async (req, res) => {
  const event = verifyWebhook(req.body, req.get('X-Renovax-Signature'), RENOVAX_WEBHOOK_SECRET);
  if (!event) return res.status(401).json({ error: 'invalid_signature' });

  const { jumpseller_key: key, jumpseller_order: order } = event.metadata || {};
  if (!key || order?.x_account_id !== JUMPSELLER_KEY) return res.json({ ignored: 'unrelated_invoice' });

  const full = ['invoice.paid', 'invoice.overpaid'].includes(event.event_type);
  const partial = ['invoice.partial', 'invoice.partial_settled'].includes(event.event_type);
  // An expired or failed invoice changes nothing: the customer may be paying a newer one.
  if (!full && !partial) return res.json({ ignored: event.event_type });

  try {
    await oneAtATime(key, async () => {
      const paidBy = store.get(`paid:${key}`);
      if (paidBy) {
        if (paidBy !== event.invoice_id) {
          console.error(`[renovax] order ${order.x_reference}: SECOND payment, invoice ${event.invoice_id}. Refund it if it is not due.`);
        }
        return;
      }
      if (full && isPaid({ status: event.status, amount: event.invoice_amount, currency: event.invoice_currency }, order)) {
        await notify(order, 'completed');
        store.set(`paid:${key}`, event.invoice_id);
      } else {
        await notify(order, 'pending', `RENOVAX Payments: payment to review, invoice ${event.invoice_id}`);
      }
    });
    return res.json({ ok: true });
  } catch (error) {
    console.error(`[renovax] order ${order.x_reference}:`, error.message);
    return res.status(503).json({ error: 'jumpseller_not_updated' }); // RENOVAX Payments sends it again
  }
});

if (require.main === module) {
  app.listen(Number(PORT), () => console.log(`RENOVAX Payments for Jumpseller listening on :${PORT}`));
}

module.exports = { app };
