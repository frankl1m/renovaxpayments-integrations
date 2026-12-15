/* Loaded by the Tiendanube checkout. Amounts are not read here: the platform sends them signed to the server. */
LoadCheckoutPaymentContext(function (Checkout, PaymentOptions) {
  var option = PaymentOptions.ExternalPayment({
    id: 'renovax_redirect',
    version: 'v2',
    onSubmit: function () {
      Checkout.processPayment({ callbackUrls: Checkout.getData('callbackUrls') })
        .then(function (payment) { window.parent.location.href = payment.redirect_url; })
        .catch(function () { Checkout.showErrorCode('payment_processing_error'); });
    },
  });
  Checkout.addPaymentOption(option);
});
