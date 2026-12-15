/**
 * RENOVAX Payments — minimal API client for the Shopify connector.
 * Mirrors the auth/error pattern of the WooCommerce and Dhru integrations.
 */

const { createHash } = require('node:crypto');

function isReusable(invoice, payload) {
  const same = Math.abs(invoice.amount - payload.amount) < 0.005
    && String(invoice.currency).toUpperCase() === String(payload.currency).toUpperCase();
  if (invoice.status === 'pending') return same && !(Date.parse(invoice.expires_at) <= Date.now());
  if (invoice.status === 'confirmed') return same; // already paid: its page says so, and a second charge is avoided
  return ['partially_paid', 'authorized', 'under_review', 'receipt_review', 'held'].includes(invoice.status);
}

/** Whether the paid invoice covers the amount: the order may have changed after the invoice was created. */
function covers(event, amount, currency) {
  return String(event.invoice_currency).toUpperCase() === String(currency).toUpperCase()
    && Number(event.invoice_amount) > Number(amount) - 0.005;
}

class RenovaxClient {
  constructor({ apiBase, token }) {
    this.apiBase = (apiBase || 'https://payments.renovax.net').replace(/\/+$/, '');
    this.token   = (token || '').trim();
  }

  async createInvoice(payload) {
    return this._request('POST', '/api/v1/merchant/invoices', payload);
  }

  /**
   * Invoice the customer can pay now. The API always answers with the first invoice of a client_remote_id,
   * even if it expired or has another amount, so a new id is derived from it: a repeated call gets the same one.
   */
  async payableInvoice(payload) {
    const base = payload.client_remote_id;
    for (let attempt = 0; attempt < 40; attempt++) {
      const invoice = await this.createInvoice(payload);
      if (!invoice?.id || !invoice.pay_url) throw new RenovaxError('renovax_http', 'Incomplete response', 200, invoice);
      if (isReusable(invoice, payload)) return invoice;
      const suffix = attempt && '-' + createHash('sha256').update(`${invoice.id}|${payload.amount}`).digest('hex').slice(0, 16);
      payload = { ...payload, client_remote_id: `${base}-${new Date().toISOString().slice(0, 10).replaceAll('-', '')}${suffix || ''}` };
    }
    throw new RenovaxError('renovax_http', `Too many expired invoices for ${base}`, 200, null);
  }

  async getInvoice(id) {
    return this._request('GET', `/api/v1/merchant/invoices/${encodeURIComponent(id)}`);
  }

  async refundInvoice(id, { amount, reason } = {}) {
    const body = {};
    if (amount !== undefined) body.amount = String(amount);
    if (reason)               body.reason = String(reason);
    return this._request('POST', `/api/v1/merchant/invoices/${encodeURIComponent(id)}/refund`, body);
  }

  async _request(method, path, body) {
    if (!this.token) throw new Error('RENOVAX Payments bearer token is not configured');

    const init = {
      method,
      headers: {
        Authorization: `Bearer ${this.token}`,
        Accept:        'application/json',
        'User-Agent':  'RenovaxShopify/1.0',
      },
    };
    if (body !== undefined) {
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(body);
    }

    const res  = await fetch(this.apiBase + path, init);
    const text = await res.text();
    let   data = null;
    try { data = text ? JSON.parse(text) : null; } catch { /* not json */ }

    if (res.status === 401 || res.status === 403) {
      throw new RenovaxError('renovax_auth', 'Authentication failed — verify RENOVAX Payments bearer token', res.status, data);
    }
    if (res.status === 422) {
      throw new RenovaxError('renovax_validation', (data && data.message) || 'Unprocessable request', res.status, data);
    }
    if (!res.ok) {
      throw new RenovaxError('renovax_http', `Unexpected status ${res.status}`, res.status, data);
    }
    return data;
  }
}

class RenovaxError extends Error {
  constructor(code, message, status, data) {
    super(message);
    this.code   = code;
    this.status = status;
    this.data   = data;
  }
}

module.exports = { RenovaxClient, RenovaxError, covers };
