/**
 * TRANSACTION_REFUND_REQUESTED
 *
 * The merchant clicked Refund in Saleor Dashboard. Forward to RENOVAX Payments.
 */

const { RenovaxClient } = require('../lib/renovax');

module.exports = async function transactionRefund({ event, config, configStore }) {
  const evt         = event?.event || event;
  const action      = evt.action || {};
  const transaction = evt.transaction || {};
  const invoiceId   = transaction.pspReference;
  const amount      = action.amount;

  if (!invoiceId) return { result: 'REFUND_FAILURE', amount: amount || 0, message: 'missing pspReference' };
  if (!config)    return { result: 'REFUND_FAILURE', amount: amount || 0, message: 'RENOVAX Payments not configured' };

  const renovax = new RenovaxClient({ apiBase: config.renovaxApiBase, token: config.renovaxBearerToken });

  try {
    const invoice = await renovax.getInvoice(invoiceId);
    // The API expects the amount in the currency received: send none when everything is refunded.
    const isFull  = Number(amount) > Number(invoice.amount) - 0.005;
    if (!isFull && (await configStore.get(`received:${invoiceId}`))?.currency !== invoice.currency) {
      throw new Error('a partial refund is only possible when the payment was received in the order currency. Refund it from the RENOVAX Payments dashboard');
    }
    const refund = await renovax.refundInvoice(invoiceId, { amount: isFull ? undefined : amount, reason: 'Saleor merchant refund' });
    if (refund?.status !== 'success') throw new Error(refund?.message || 'refund failed');
    return {
      result:       'REFUND_SUCCESS',
      amount,
      // invoice.refunded reports a full refund again: Saleor only skips it with the same reference.
      pspReference: isFull ? invoiceId : refund.provider_refund_id || `${invoiceId}:${Date.now()}`,
      message:      'Refund accepted by RENOVAX Payments',
    };
  } catch (err) {
    return { result: 'REFUND_FAILURE', amount: amount || 0, message: `RENOVAX Payments error: ${err.message}` };
  }
};
