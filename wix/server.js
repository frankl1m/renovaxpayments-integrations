/**
 * RENOVAX Payments — Wix Payment Provider SPI service.
 *
 * Implements the four endpoints Wix calls on a payment provider:
 *   POST /v1/connect-account     — verify merchant credentials
 *   POST /v1/create-transaction  — start a payment (returns redirectUrl to RENOVAX Payments)
 *   POST /v1/refund-transaction  — refund a previous transaction
 * And exposes the RENOVAX Payments webhook receiver:
 *   POST /webhooks/renovax       — RENOVAX Payments -> Wix (notifies payment status)
 *
 * Wix sends every request as a JWS (RS256). The body is verified using the
 * public key uploaded in the Wix Dev Center.
 *
 * Reference: https://dev.wix.com/api/rest/wix-payments/payments/payment-provider-spi
 */

require('dotenv').config();
const crypto   = require('node:crypto');
const express  = require('express');
const { RenovaxClient } = require('./lib/renovax');
const { submitWixEvent } = require('./lib/submit-event');
const { verifyWixJws }  = require('./lib/wix-jws');
const { buyerFields }   = require('./lib/buyer');

const {
  RENOVAX_API_BASE,
  RENOVAX_BEARER_TOKEN,
  RENOVAX_WEBHOOK_SECRET,
  WIX_APP_ID,
  WIX_PUBLIC_KEY,
  PORT = 3000,
  INVOICE_TTL_MINUTES = '15',
} = process.env;

const renovax = new RenovaxClient({ apiBase: RENOVAX_API_BASE, token: RENOVAX_BEARER_TOKEN });
const app     = express();

app.use('/v1', express.text({ type: '*/*', limit: '1mb' }));

const wixUnauthorized = (res) =>
  res.status(401).json({ errorCode: 'INVALID_REQUEST', errorMessage: 'invalid_signature' });

function fromMinor(amount, currency) {
  if (!/^\d+$/.test(String(amount)) || BigInt(amount) <= 0n) throw new Error('Invalid minor amount');
  const digits = new Intl.NumberFormat('en', { style: 'currency', currency }).resolvedOptions().maximumFractionDigits;
  const value = String(amount).padStart(digits + 1, '0');
  return digits ? value.slice(0, -digits) + '.' + value.slice(-digits) : value;
}

function decodeWix(req, res) {
  const digest = req.get('Digest');
  let decoded;
  try {
    if (digest) {
      const claims = verifyWixJws(digest.replace(/^JWT=/, ''), WIX_PUBLIC_KEY);
      const hash = crypto.createHash('sha256').update(req.body).digest('hex');
      if (claims?.exp > Date.now() / 1000 && claims.data?.SHA256 === hash) decoded = JSON.parse(req.body);
    } else {
      decoded = verifyWixJws(req.body, WIX_PUBLIC_KEY);
    }
  } catch { decoded = null; }
  if (!decoded) { wixUnauthorized(res); return null; }
  return decoded;
}

const apiAddress = (a) => a && ({
  first_name: a.firstName,
  last_name: a.lastName,
  phone: a.phone,
  address_line1: a.address || [a.street, a.houseNumber].filter(Boolean).join(' '),
  city: a.city,
  state: a.state,
  postal_code: a.zipCode,
  country: a.countryCode,
});

app.get('/healthz', (_req, res) => res.json({ ok: true }));

/**
 * POST /v1/connect-account
 * Wix sends the merchant credentials when the merchant adds the provider.
 * We accept any combination as long as the bearer token is valid against
 * the RENOVAX Payments API. (We do not store credentials per merchant — this service
 * is single-tenant; deploy one instance per RENOVAX Payments merchant.)
 */
app.post('/v1/connect-account', async (req, res) => {
  const data = decodeWix(req, res);
  if (!data) return;

  if (!RENOVAX_BEARER_TOKEN) {
    return res.json({
      reasonCode: 1001,
      errorCode:  'CONFIG_ERROR',
      errorMessage: 'RENOVAX Payments bearer token is not configured on the SPI service.',
    });
  }

  return res.json({
    accountId:    data.merchantCredentials?.accountId || data.requestId || 'renovax-merchant',
    accountName:  'RENOVAX Payments',
    accountEmail: data.merchantCredentials?.email || '',
  });
});

/**
 * POST /v1/create-transaction
 * Returns a redirectUrl pointing to the RENOVAX Payments hosted checkout.
 */
app.post('/v1/create-transaction', async (req, res) => {
  const data = decodeWix(req, res);
  if (!data) return;

  const tx       = data.transaction || data;
  const order    = tx.order || {};
  const amountM  = order.description?.totalAmount ?? order.totalAmount?.amount ?? tx.amount;
  const currency = order.description?.currency || order.totalAmount?.currency || tx.currency || 'USD';
  const wixTxId  = data.wixTransactionId || tx.wixTransactionId;
  const { billingAddress, shippingAddress } = order.description || {};
  const email    = billingAddress?.email || order.buyerInfo?.email || '';

  if (!wixTxId) return res.status(400).json({ errorCode: 'MISSING_TRANSACTION_ID' });
  try {
    const invoice = await renovax.createInvoice({
      amount:             fromMinor(amountM, currency),
      currency,
      client_remote_id:   String(wixTxId),
      success_url:        order.returnUrls?.successUrl || '',
      cancel_url:         order.returnUrls?.cancelUrl || order.returnUrls?.errorUrl || '',
      expires_in_minutes: Math.max(1, Math.min(1440, parseInt(INVOICE_TTL_MINUTES, 10) || 15)),
      ...buyerFields(email, apiAddress(billingAddress), apiAddress(shippingAddress)),
      metadata: {
        wix_app_id:         WIX_APP_ID,
        wix_transaction_id: String(wixTxId),
        wix_order_id:       String(order.id || ''),
        wix_buyer_email:    String(email),
      },
    });

    return res.json({
      pluginTransactionId: invoice.id,
      redirectUrl:         invoice.pay_url,
    });
  } catch (err) {
    console.error('[renovax] create-transaction failed', err);
    return res.json({
      pluginTransactionId: '',
      reasonCode: err.code === 'renovax_auth' ? 1002 : 1003,
      errorCode:  err.code || 'GENERAL_DECLINE',
      errorMessage: err.message,
    });
  }
});

/**
 * POST /v1/refund-transaction
 * Wix issues a refund for a previously confirmed transaction.
 */
app.post('/v1/refund-transaction', async (req, res) => {
  const data = decodeWix(req, res);
  if (!data) return;

  const wixRefundId = data.wixRefundId || crypto.randomUUID();
  const invoiceId   = data.pluginTransactionId;
  const amountMinor = data.refundAmount ?? data.refund?.amount;

  try {
    const invoice = await renovax.getInvoice(invoiceId);
    const refund = await renovax.refundInvoice(invoiceId, {
      amount: fromMinor(amountMinor, invoice.currency),
      reason: data.refund?.reason || 'Wix refund',
    });
    return res.json({ pluginRefundId: refund.provider_refund_id || `${invoiceId}:${wixRefundId}` });
  } catch (err) {
    console.error('[renovax] refund failed', err);
    return res.json({
      pluginRefundId: '',
      reasonCode: 1013,
      errorCode:  err.code || 'GENERAL_DECLINE',
      errorMessage: err.message,
    });
  }
});

/**
 * POST /webhooks/renovax
 * Receives RENOVAX Payments payment confirmation. We notify Wix via the
 * Payment Status Update API (caller must include the Wix transaction ID
 * captured in metadata.wix_transaction_id).
 *
 */
app.post('/webhooks/renovax', express.raw({ type: 'application/json', limit: '1mb' }), async (req, res) => {
  if (!RENOVAX_WEBHOOK_SECRET) {
    return res.status(500).json({ ok: false, error: 'webhook_secret_not_configured' });
  }
  const headerSig = req.get('X-Renovax-Signature') || '';
  const provided  = headerSig.replace(/^sha256=/, '');
  const expected  = crypto.createHmac('sha256', RENOVAX_WEBHOOK_SECRET).update(req.body).digest('hex');
  if (!provided || provided.length !== expected.length ||
      !crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(provided))) {
    return res.status(401).json({ ok: false, error: 'invalid_signature' });
  }

  let event;
  try { event = JSON.parse(req.body.toString('utf8')); }
  catch { return res.status(400).json({ ok: false, error: 'invalid_json' }); }

  const eventType = req.get('X-Renovax-Event-Type') || event.event_type;
  const wixTxId   = event.metadata?.wix_transaction_id;
  if (!wixTxId) return res.json({ ok: true, ignored: 'unrelated_invoice' });

  console.log(`[renovax] webhook ${eventType} wixTxId=${wixTxId} status=${event.status}`);

  const transaction = { wixTransactionId: wixTxId, pluginTransactionId: event.invoice_id };
  if (['invoice.failed', 'invoice.expired', 'invoice.voided'].includes(eventType)) {
    transaction.reasonCode = 6000;
    transaction.errorCode = eventType;
  } else if (!['invoice.paid', 'invoice.overpaid'].includes(eventType) || event.status !== 'confirmed') {
    return res.json({ ok: true, ignored: eventType });
  }
  try {
    await submitWixEvent({ transaction });
    return res.json({ ok: true });
  } catch (error) {
    console.error('[renovax] Wix event delivery failed:', error.message);
    return res.status(503).json({ ok: false, error: 'wix_delivery_failed' });
  }
});

app.listen(Number(PORT), () => {
  console.log(`RENOVAX Payments Wix SPI listening on :${PORT}`);
});
