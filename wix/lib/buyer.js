/**
 * Buyer data for the invoice, limited to what the API accepts: a value it rejects would block the payment.
 * Addresses use the API keys. An incomplete address is dropped, keeping name and phone.
 */
const LIMITS = {
  first_name: 80, last_name: 80, phone: 30, address_line1: 200, address_line2: 200,
  city: 100, state: 100, postal_code: 20, country: 2,
};
const EMAIL = /^[\w%+'-]+(\.[\w%+'-]+)*@([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/i;
const clean = (value, max) => [...String(value ?? '').trim()].slice(0, max).join('');

function cleanAddress(address) {
  const out = {};
  for (const [key, max] of Object.entries(LIMITS)) {
    const value = key === 'country' && !/^[a-z]{2}$/i.test(String(address[key] ?? '').trim()) ? '' : clean(address[key], max);
    if (value) out[key] = key === 'country' ? value.toUpperCase() : value;
  }
  if (out.address_line1 && out.city && out.postal_code && out.country) return out;
  const { first_name, last_name, phone } = out;
  return { first_name, last_name, phone };
}

function buyerFields(email, billing, shipping) {
  const fields = {};
  for (const [type, address] of Object.entries({ billing, shipping })) {
    const out = cleanAddress(address || {});
    if (Object.values(out).some(Boolean)) fields[type] = out;
  }
  const name = clean([fields.billing?.first_name, fields.billing?.last_name].filter(Boolean).join(' '), 150);
  if (name) fields.customer_name = name;
  const mail = String(email ?? '').trim();
  if (mail.length <= 254 && EMAIL.test(mail)) fields.customer_email = mail;
  return fields;
}

module.exports = { buyerFields };
