import hashlib
import hmac
import json
from unittest.mock import patch

from odoo.exceptions import ValidationError
from odoo.tests import tagged
from odoo.tools import mute_logger

from odoo.addons.payment.tests.http_common import PaymentHttpCommon
from odoo.addons.payment_renovax.controllers.main import RenovaxController

SEND = 'odoo.addons.payment.models.payment_provider.PaymentProvider._send_api_request'


@tagged('post_install', '-at_install')
class RenovaxTest(PaymentHttpCommon):

    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.provider = cls._prepare_provider('renovax', update_values={
            'renovax_bearer_token': 'token',
            'renovax_webhook_secret': 'secret',
        })
        cls.payment_method = cls.provider.with_context(active_test=False).payment_method_ids[:1]
        cls.payment_method_id = cls.payment_method.id
        cls.currency = cls.currency_euro

    def _create_renovax_tx(self, **values):
        return self._create_transaction('redirect', provider_reference='inv', **values)

    def _event(self, status='confirmed', **values):
        return {
            'event_type': 'invoice.paid', 'status': status, 'invoice_id': 'inv', 'currency': 'USDT',
            'invoice_amount': str(self.amount), 'invoice_currency': 'EUR',
            'metadata': {'odoo_reference': self.reference}, **values,
        }

    def _post_event(self, event, secret='secret'):
        body = json.dumps(event).encode()
        signature = hmac.new(secret.encode(), body, hashlib.sha256).hexdigest()
        return self.url_open(self._build_url(RenovaxController._webhook_url), data=body, headers={
            'Content-Type': 'application/json', 'X-Renovax-Signature': f'sha256={signature}',
        })

    # === INVOICE === #

    def test_provider_setup(self):
        self.assertEqual(self.provider.support_refund, 'partial')
        self.assertEqual(self.payment_method.code, 'renovax')
        self.assertTrue(self.payment_method.active)

    def test_redirects_to_the_payment_page(self):
        tx = self._create_transaction('redirect')
        with patch(SEND, return_value={'id': 'inv', 'pay_url': 'https://pay.test/inv'}) as send:
            values = tx._get_processing_values()
        self.assertIn('action="https://pay.test/inv"', values['redirect_form_html'])
        self.assertEqual(tx.provider_reference, 'inv')
        payload = send.call_args.kwargs['json']
        self.assertEqual((payload['amount'], payload['currency']), ('1111.11', 'EUR'))
        self.assertTrue(payload['client_remote_id'].startswith(tx.reference))
        self.assertEqual(payload['customer_name'], 'Norbert Buyer')
        self.assertEqual(payload['customer_email'], 'norbert.buyer@example.com')
        self.assertEqual(payload['locale'], 'en')
        self.assertEqual(payload['billing'], {
            'first_name': 'Norbert', 'last_name': 'Buyer', 'phone': '0032 12 34 56 78',
            'address_line1': 'Huge Street 2/543', 'city': 'Sin City', 'postal_code': '1000',
            'country': 'BE',
        })

    def test_buyer_data_never_breaks_the_api_rules(self):
        partner = self.env['res.partner'].create({
            'name': 'É' * 200, 'street': 'Street', 'email': 'a..b@example.com',
        })
        fields = self._create_transaction('redirect', partner_id=partner.id)._renovax_buyer_fields()
        self.assertEqual(fields['billing'], {'first_name': 'É' * 80})
        self.assertEqual(len(fields['customer_name']), 150)
        self.assertNotIn('customer_email', fields)

    def test_order_data_is_sent_when_sales_is_installed(self):
        if 'sale.order' not in self.env:
            self.skipTest("sale is not installed")
        shipping = self.env['res.partner'].create({
            'name': 'Ana Ruiz', 'street': 'Calle 1', 'city': 'Madrid', 'zip': '28001',
            'country_id': self.env.ref('base.es').id,
        })
        order = self.env['sale.order'].create({
            'partner_id': self.partner.id, 'partner_shipping_id': shipping.id,
        })
        payload = self._create_transaction(
            'redirect', sale_order_ids=[(6, 0, order.ids)]
        )._renovax_prepare_invoice_payload()
        self.assertIn(f'/my/orders/{order.id}?access_token=', payload['order_url'])
        self.assertTrue(payload['order_url'].startswith('http'))
        self.assertEqual(payload['shipping']['country'], 'ES')

    # === WEBHOOK === #

    def test_paid_event_confirms_the_transaction(self):
        tx = self._create_renovax_tx()
        self.assertEqual(self._post_event(self._event()).status_code, 200)
        self.assertEqual(self._post_event(self._event()).status_code, 200)  # Repeated.
        self.assertEqual((tx.state, tx.renovax_received_currency), ('done', 'USDT'))

    @mute_logger('odoo.addons.payment_renovax.controllers.main')
    def test_invalid_signature_is_rejected(self):
        tx = self._create_renovax_tx()
        self.assertEqual(self._post_event(self._event(), secret='other').status_code, 403)
        self.provider.state = 'disabled'
        self.provider.renovax_webhook_secret = False
        self.assertEqual(self._post_event(self._event(), secret='').status_code, 403)
        self.assertEqual(tx.state, 'draft')

    def test_other_amount_currency_or_invoice_is_not_accepted(self):
        for values in ({'invoice_amount': '1'}, {'invoice_currency': 'USD'}, {'invoice_id': 'other'}):
            with self.subTest(values), mute_logger(
                'odoo.addons.payment_renovax.models.payment_transaction'
            ):
                tx = self._create_renovax_tx(reference=f'Other {values}')
                self._post_event(self._event(metadata={'odoo_reference': tx.reference}, **values))
                self.assertNotEqual(tx.state, 'done')

    def test_partial_payment_waits_and_expiry_cancels(self):
        tx = self._create_renovax_tx()
        self._post_event(self._event('partially_paid'))
        self.assertEqual(tx.state, 'pending')
        self.assertIn('partial payment', tx.state_message)
        self._post_event(self._event('expired'))
        self.assertEqual(tx.state, 'cancel')
        self._post_event(self._event())
        self.assertEqual(tx.state, 'done', "a late payment must not be lost")

    @mute_logger('odoo.addons.payment.models.payment_transaction')
    def test_unknown_transactions(self):
        event = self._event(metadata={'odoo_reference': 'unknown'})
        self.assertEqual(self._post_event(event).status_code, 503)
        self.assertEqual(self._post_event(self._event(metadata=None)).status_code, 200)
        self.assertEqual(self._post_event([]).status_code, 400)

    @mute_logger('odoo.addons.payment_renovax.controllers.main')
    def test_return_reads_the_invoice_from_the_api(self):
        tx = self._create_renovax_tx()
        url = self._build_url(RenovaxController._return_url)
        with patch(SEND, side_effect=ValidationError("down")):
            response = self._make_http_get_request(url, params={'reference': tx.reference})
        self.assertTrue(response.url.endswith('/payment/status'))
        self.assertEqual(tx.state, 'draft')
        invoice = {'id': 'inv', 'amount': str(self.amount), 'currency': 'EUR', 'status': 'confirmed'}
        with patch(SEND, return_value=invoice):
            self._make_http_get_request(url, params={'reference': tx.reference})
        self.assertEqual(tx.state, 'done')

    # === REFUNDS === #

    def test_full_refund_sends_no_amount_and_is_registered_once(self):
        tx = self._create_renovax_tx(state='done')
        with patch(SEND, return_value={'status': 'success', 'provider_refund_id': 're'}) as send:
            refund = tx._refund()
        self.assertEqual(send.call_args.kwargs['json'], {})
        self.assertEqual((refund.state, refund.provider_reference), ('done', 're'))
        self._post_event(self._event('refunded'))
        self.assertEqual(len(tx.child_transaction_ids), 1)

    def test_partial_refund_needs_the_currency_of_the_order(self):
        tx = self._create_renovax_tx(state='done', renovax_received_currency='USDT')
        with patch(SEND, return_value={'status': 'success'}) as send:
            self.assertEqual(tx._refund(10).state, 'error')
            send.assert_not_called()
            tx.renovax_received_currency = 'EUR'
            self.assertEqual(tx._refund(10).state, 'done')
        self.assertEqual(send.call_args.kwargs['json'], {'amount': '10.00'})

    def test_refund_made_in_the_dashboard_is_registered(self):
        tx = self._create_renovax_tx(state='done')
        self._post_event(self._event('refunded'))
        self._post_event(self._event('refunded'))
        refund = tx.child_transaction_ids
        self.assertEqual(len(refund), 1)
        self.assertEqual((refund.state, refund.amount), ('done', -self.amount))
