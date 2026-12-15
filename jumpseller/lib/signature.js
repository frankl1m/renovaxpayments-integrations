const crypto = require('node:crypto');

/**
 * HMAC-SHA256 of every x_ parameter except x_signature, sorted by name and joined as name + value.
 * Jumpseller signs line breaks as the two characters \n, and browsers send them as CRLF.
 */
function sign(params, secret) {
  const text = Object.keys(params)
    .filter((key) => key.startsWith('x_') && key !== 'x_signature')
    .sort()
    .map((key) => key + String(params[key]).replace(/\r?\n/g, '\\n'))
    .join('');
  return crypto.createHmac('sha256', secret).update(text, 'utf8').digest('hex');
}

module.exports = { sign };
