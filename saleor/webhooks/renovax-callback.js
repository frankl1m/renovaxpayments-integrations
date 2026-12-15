/**
 * RENOVAX Payments -> us. Async callback when an invoice changes state.
 *
 * Resolves the Saleor tenant from `metadata.saleor_api_url` set at
 * invoice creation time, then calls `transactionEventReport` so Saleor
 * moves the order to the right state.
 */

const crypto = require('node:crypto');
const { mapRenovaxEvent, pickAmount } = require('../lib/event-map');
const { SaleorClient } = require('../lib/saleor-client');

function verifyHmac(secret, rawBody, headerSig) {
  if (!secret || !headerSig) return false;
  const provided = String(headerSig).replace(/^sha256=/, '');
  const expected = crypto.createHmac('sha256', secret).update(rawBody).digest('hex');
  if (provided.length !== expected.length) return false;
  try { return crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(provided)); }
  catch { return false; }
}

const seenEvents = new Map();
const EVENT_TTL  = 7 * 24 * 60 * 60 * 1000;
function isDuplicate(id) {
  if (!id) return false;
  const now = Date.now();
  for (const [k, t] of seenEvents) if (now - t > EVENT_TTL) seenEvents.delete(k);
  return seenEvents.has(id);
}

async function handleRenovaxWebhook(req, res, { apl, configStore }) {
  const rawBody    = req.body;
  const headerSig  = req.get('X-Renovax-Signature');
  const eventId    = req.get('X-Renovax-Event-Id');

  let event;
  try { event = JSON.parse(rawBody.toString('utf8')); }
  catch { return res.status(400).json({ ok: false, error: 'invalid_json' }); }

  const saleorApiUrl = event?.metadata?.saleor_api_url;
  if (!saleorApiUrl) return res.json({ ok: true, ignored: 'unrelated_invoice' });

  const cfg = await configStore.get(saleorApiUrl);
  // 503 is retried for days; three 404 answers would disable the merchant's webhook.
  if (!cfg) return res.status(503).json({ ok: false, error: 'unknown_tenant' });

  if (!verifyHmac(cfg.renovaxWebhookSecret, rawBody, headerSig)) {
    return res.status(401).json({ ok: false, error: 'invalid_signature' });
  }

  if (isDuplicate(eventId)) return res.json({ ok: true, duplicate: true });

  const auth = await apl.get(saleorApiUrl);
  if (!auth) return res.status(503).json({ ok: false, error: 'unknown_app_install' });

  const eventType = event.event_type;
  const mapped = mapRenovaxEvent(eventType);
  if (!mapped || (mapped.type === 'CHARGE_SUCCESS' && event.status !== 'confirmed')) {
    return res.json({ ok: true, ignored: eventType });
  }

  const transactionId = event?.metadata?.saleor_transaction_id;
  if (!transactionId) return res.status(400).json({ ok: false, error: 'missing_saleor_transaction_id' });

  const saleor = new SaleorClient({ saleorApiUrl, appToken: auth.token });
  try {
    if (mapped.type === 'CHARGE_SUCCESS') await configStore.set(`received:${event.invoice_id}`, { currency: event.currency });
    await saleor.transactionEventReport({
      id:           transactionId,
      type:         mapped.type,
      amount:       String(pickAmount(event)),
      pspReference: event.id || event.invoice_id,
      time:         new Date().toISOString(),
      externalUrl:  event.pay_url || null,
      message:      mapped.message || `RENOVAX Payments ${eventType}`,
    });
    if (eventId) seenEvents.set(eventId, Date.now());
    return res.json({ ok: true });
  } catch (err) {
    console.error('[renovax->saleor] transactionEventReport failed', err);
    return res.status(503).json({ ok: false, error: 'saleor_report_failed', detail: err.message });
  }
}

module.exports = { handleRenovaxWebhook, verifyHmac, isDuplicate };
