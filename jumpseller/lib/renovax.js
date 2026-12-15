/** RENOVAX Payments API client. The same file is used by jumpseller/ and ecwid/. */
const crypto = require('node:crypto');

const sameText = (a, b) => {
  const [x, y] = [a, b].map((text) => crypto.createHash('sha256').update(String(text ?? '')).digest());
  return crypto.timingSafeEqual(x, y);
};

/** Whether the customer can still use this invoice to pay $payload (or has already paid it). */
function isReusable(invoice, { amount, currency }) {
  const same = Math.abs(Number(invoice.amount) - Number(amount)) < 0.005 && invoice.currency === currency;
  const status = invoice.status || 'pending';
  if (status === 'pending') return same && (!invoice.expires_at || Date.parse(invoice.expires_at) > Date.now());
  if (status === 'confirmed') return same;
  return ['partially_paid', 'authorized', 'under_review', 'receipt_review', 'held'].includes(status);
}

class RenovaxClient {
  constructor({ apiBase, token, userAgent }) {
    this.apiBase = (apiBase || 'https://payments.renovax.net').replace(/\/+$/, '');
    this.token = (token || '').trim();
    this.userAgent = userAgent;
  }

  /**
   * The API answers with the first invoice of a client_remote_id, even if it expired or has another amount.
   * The ids derived here are stable, so a double click still gets a single new invoice.
   */
  async payableInvoice(payload) {
    const base = payload.client_remote_id;
    const day = new Date().toISOString().slice(0, 10).replaceAll('-', '');
    let id = base;
    for (let attempt = 0; attempt < 40; attempt++) {
      const invoice = await this.request('POST', '/api/v1/merchant/invoices', { ...payload, client_remote_id: id });
      if (!invoice?.id || !invoice.pay_url) throw new Error('RENOVAX Payments returned an incomplete response');
      if (isReusable(invoice, payload)) return invoice;
      const hash = crypto.createHash('sha256').update(`${invoice.id}|${payload.amount}`).digest('hex').slice(0, 16);
      id = attempt === 0 ? `${base}-${day}` : `${base}-${day}-${hash}`;
    }
    throw new Error(`Too many expired invoices for ${base}`);
  }

  getInvoice(id) {
    return this.request('GET', `/api/v1/merchant/invoices/${encodeURIComponent(id)}`);
  }

  async request(method, path, body) {
    const response = await fetch(this.apiBase + path, {
      method,
      signal: AbortSignal.timeout(15000),
      headers: {
        Authorization: `Bearer ${this.token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'User-Agent': this.userAgent,
      },
      body: body && JSON.stringify(body),
    });
    const data = await response.json().catch(() => null);
    if (!response.ok || !data) throw new Error(`RENOVAX Payments HTTP ${response.status}: ${data?.message || 'unexpected response'}`);
    return data;
  }
}

/** @return the event, or null if the signature is not valid */
function verifyWebhook(rawBody, signature, secret) {
  if (!secret || !Buffer.isBuffer(rawBody)) return null;
  const expected = crypto.createHmac('sha256', secret).update(rawBody).digest('hex');
  if (!sameText(expected, String(signature || '').replace(/^sha256=/, ''))) return null;
  try { return JSON.parse(rawBody.toString('utf8')); } catch { return null; }
}

/** Runs the tasks of one order one after another: the return page and the webhook often arrive together. */
const queues = new Map();
function oneAtATime(key, task) {
  const run = (queues.get(key) || Promise.resolve()).catch(() => {}).then(task);
  queues.set(key, run);
  const clean = () => { if (queues.get(key) === run) queues.delete(key); };
  run.then(clean, clean);
  return run;
}

module.exports = { RenovaxClient, isReusable, verifyWebhook, sameText, oneAtATime };
