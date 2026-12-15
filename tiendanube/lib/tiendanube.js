const crypto = require('node:crypto');

const API = 'https://api.tiendanube.com/2025-03';

function sameText(a, b) {
  const [x, y] = [Buffer.from(String(a)), Buffer.from(String(b))];
  return x.length === y.length && crypto.timingSafeEqual(x, y); // timingSafeEqual throws on different lengths
}

class TiendanubeClient {
  constructor({ storeId, token, userAgent }) {
    this.base = `${API}/${encodeURIComponent(storeId)}`;
    this.headers = { Authorization: `Bearer ${token}`, 'User-Agent': userAgent, 'Content-Type': 'application/json; charset=utf-8' };
  }

  async request(method, path, body) {
    const res = await fetch(this.base + path, { method, headers: this.headers, body: JSON.stringify(body), signal: AbortSignal.timeout(10000) });
    const data = await res.json().catch(() => null);
    if (!res.ok) throw new Error(`Tiendanube HTTP ${res.status} on ${path}: ${JSON.stringify(data)}`);
    return data;
  }

  createTransaction(orderId, data) { return this.request('POST', `/orders/${encodeURIComponent(orderId)}/transactions`, data); }

  createEvent(orderId, transactionId, data) {
    return this.request('POST', `/orders/${encodeURIComponent(orderId)}/transactions/${encodeURIComponent(transactionId)}/events`, data);
  }
}

async function exchangeCode({ appId, secret, code, userAgent }) {
  const res = await fetch('https://www.tiendanube.com/apps/authorize/token', {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'User-Agent': userAgent }, signal: AbortSignal.timeout(10000),
    body: JSON.stringify({ client_id: appId, client_secret: secret, grant_type: 'authorization_code', code }),
  });
  const data = await res.json().catch(() => null);
  const storeId = data?.user_id ?? data?.store_id;
  if (!res.ok || !data?.access_token || !storeId) throw new Error(`Tiendanube authorization HTTP ${res.status}`);
  return { storeId: String(storeId), token: data.access_token };
}

/** Payment requests are signed by the platform: RSA-SHA256 over "URL|timestamp|base64(sha256(body))". */
function verifyPaymentRequest({ url, rawBody, timestamp, signature, publicKey }) {
  if (!signature || !(Math.abs(Date.now() - Number(timestamp)) < 5 * 60 * 1000)) return false;
  try {
    const body   = JSON.stringify(JSON.parse(rawBody.toString('utf8')));
    const digest = crypto.createHash('sha256').update(body).digest('base64');
    return crypto.verify('RSA-SHA256', Buffer.from(`${url}|${timestamp}|${digest}`), publicKey, Buffer.from(signature, 'base64'));
  } catch { return false; }
}

const verifyWebhook = (rawBody, header, secret) =>
  Boolean(secret && header) && sameText(crypto.createHmac('sha256', secret).update(rawBody).digest('hex'), header);

module.exports = { TiendanubeClient, exchangeCode, sameText, verifyPaymentRequest, verifyWebhook };
