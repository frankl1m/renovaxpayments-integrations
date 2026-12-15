const crypto = require('node:crypto');

/** Payment request from Ecwid: url-safe base64 of IV (16) + AES-128-GCM text + tag (16). Throws if it was altered. */
function decodePayload(data, clientSecret) {
  const bytes = Buffer.from(String(data || ''), 'base64url');
  if (bytes.length <= 32) throw new Error('empty payment request');
  const decipher = crypto.createDecipheriv('aes-128-gcm', clientSecret.slice(0, 16), bytes.subarray(0, 16), { authTagLength: 16 });
  decipher.setAuthTag(bytes.subarray(-16));
  return JSON.parse(Buffer.concat([decipher.update(bytes.subarray(16, -16)), decipher.final()]).toString('utf8'));
}

module.exports = { decodePayload };
