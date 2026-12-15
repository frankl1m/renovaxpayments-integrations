/**
 * TRANSACTION_PROCESS_SESSION
 *
 * Storefront polls this to learn the current invoice state without
 * waiting for the async webhook. We re-read the invoice from RENOVAX Payments
 * and answer with the matching Saleor result.
 */

const { RenovaxClient } = require('../lib/renovax');

const STATUS_TO_RESULT = {
  confirmed: 'CHARGE_SUCCESS',
  overpaid:  'CHARGE_SUCCESS',
  partially_paid: 'CHARGE_REQUEST',
  partially_settled: 'CHARGE_FAILURE',
  pending:   'CHARGE_REQUEST',
  expired:   'CHARGE_FAILURE',
  voided:    'CHARGE_FAILURE',
  failed:    'CHARGE_FAILURE',
};

module.exports = async function transactionProcess({ event, config }) {
  const evt        = event?.event || event;
  const action     = evt.action || {};
  const transaction= evt.transaction || {};
  const invoiceId  = transaction.pspReference;
  const amount     = action.amount;

  if (!invoiceId)  return { result: 'CHARGE_FAILURE', amount: amount || 0, message: 'missing pspReference' };
  if (!config)     return { result: 'CHARGE_FAILURE', amount: amount || 0, message: 'RENOVAX Payments not configured' };

  const renovax = new RenovaxClient({ apiBase: config.renovaxApiBase, token: config.renovaxBearerToken });

  try {
    const invoice = await renovax.getInvoice(invoiceId);
    const result  = STATUS_TO_RESULT[invoice.status] || 'CHARGE_REQUEST';
    return {
      result,
      amount:       invoice.amount ?? amount,
      pspReference: invoice.id,
      message:      `RENOVAX Payments status: ${invoice.status}`,
      externalUrl:  invoice.pay_url,
    };
  } catch (err) {
    // Not knowing the state is not a failed payment: the webhook reports it later.
    return { result: 'CHARGE_REQUEST', amount: amount || 0, pspReference: invoiceId, message: `RENOVAX Payments error: ${err.message}` };
  }
};
