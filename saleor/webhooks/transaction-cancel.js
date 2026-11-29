/**
 * TRANSACTION_CANCELATION_REQUESTED
 *
 * Void an authorization or acknowledge a link that already expired.
 */

const { RenovaxClient } = require('../lib/renovax');

module.exports = async function transactionCancel({ event, config }) {
  const evt         = event?.event || event;
  const transaction = evt.transaction || {};
  const invoiceId   = transaction.pspReference;

  if (!invoiceId) return { result: 'CANCEL_FAILURE', amount: 0, message: 'missing pspReference' };
  if (!config)    return { result: 'CANCEL_FAILURE', amount: 0, message: 'RENOVAX Payments not configured' };

  const renovax = new RenovaxClient({ apiBase: config.renovaxApiBase, token: config.renovaxBearerToken });

  try {
    const invoice = await renovax.getInvoice(invoiceId);
    if (invoice.status === 'voided' || invoice.status === 'expired') {
      return { result: 'CANCEL_SUCCESS', amount: 0, pspReference: invoiceId };
    }
    if (!['authorized', 'under_review'].includes(invoice.status)) {
      return { result: 'CANCEL_FAILURE', amount: 0, message: 'Only an authorization can be voided. Pending links may still be paid until expiry.' };
    }
    await renovax.voidInvoice(invoiceId);
    return { result: 'CANCEL_SUCCESS', amount: 0, pspReference: invoiceId, message: 'Invoice canceled' };
  } catch (err) {
    return { result: 'CANCEL_FAILURE', amount: 0, message: `RENOVAX Payments error: ${err.message}` };
  }
};
