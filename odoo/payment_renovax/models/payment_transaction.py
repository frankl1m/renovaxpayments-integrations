import re
from urllib.parse import urlencode

from odoo import _, api, fields, models
from odoo.exceptions import ValidationError
from odoo.tools import urls

from odoo.addons.payment import utils as payment_utils
from odoo.addons.payment.const import CURRENCY_MINOR_UNITS
from odoo.addons.payment.logging import get_payment_logger
from odoo.addons.payment_renovax.controllers.main import RenovaxController


_logger = get_payment_logger(__name__)

# What the API accepts in an address: a value it rejects would block the payment.
ADDRESS_LIMITS = {
    'first_name': 80, 'last_name': 80, 'phone': 30, 'address_line1': 200, 'address_line2': 200,
    'city': 100, 'state': 100, 'postal_code': 20, 'country': 2,
}
EMAIL = re.compile(
    r"[\w%+'-]+(\.[\w%+'-]+)*@([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}", re.ASCII | re.IGNORECASE
)
LOCALES = ('en', 'es', 'fr', 'pt', 'ru', 'ar')


class PaymentTransaction(models.Model):
    _inherit = 'payment.transaction'

    renovax_received_currency = fields.Char(
        string="Currency Received by RENOVAX", readonly=True,
        help="The currency the customer paid in, which refunds are made in.",
    )

    def _get_specific_rendering_values(self, processing_values):
        """Override of `payment` to create the invoice and return its payment page."""
        if self.provider_code != 'renovax':
            return super()._get_specific_rendering_values(processing_values)

        try:
            invoice = self._send_api_request(
                'POST', '/api/v1/merchant/invoices', json=self._renovax_prepare_invoice_payload()
            )
        except ValidationError as error:
            self._set_error(str(error))
            return {}

        self.provider_reference = invoice['id']
        return {'api_url': invoice['pay_url']}

    def _renovax_prepare_invoice_payload(self):
        """Create the payload of the invoice based on the transaction values."""
        base_url = self.provider_id.get_base_url()
        return_url = f'{urls.urljoin(base_url, RenovaxController._return_url)}?' + urlencode(
            {'reference': self.reference}
        )
        decimal_places = CURRENCY_MINOR_UNITS.get(
            self.currency_id.name, self.currency_id.decimal_places
        )
        # The API returns the first invoice of an id forever. A database created again repeats its
        # references, so the id of the database is part of it.
        database = self.env['ir.config_parameter'].sudo().get_param('database.uuid', '')[:8]
        locale = (self.partner_lang or '')[:2]

        payload = {
            'amount': f'{self.amount:.{decimal_places}f}',
            'currency': self.currency_id.name,
            'client_remote_id': f'{self.reference[:90]}-{database}-{self.id}',
            'success_url': return_url,
            'cancel_url': return_url,
            'metadata': {'odoo_reference': self.reference},
            **self._renovax_buyer_fields(),
        }
        if locale in LOCALES:
            payload['locale'] = locale
        if order_path := self._renovax_order_path():
            payload['order_url'] = urls.urljoin(base_url, order_path)
        return payload

    def _renovax_linked_document(self):
        """Return the sales order or the customer invoice, if those apps are installed."""
        for field in ('sale_order_ids', 'invoice_ids'):
            if field in self._fields and self[field]:
                return self[field][0]
        return None

    def _renovax_order_path(self):
        document = self._renovax_linked_document()
        return document.get_portal_url() if document else None

    def _renovax_buyer_fields(self):
        """Return the buyer data, limited to what the API accepts."""
        def split_name(name):
            return payment_utils.split_partner_name(name) if (name or '').strip() else ('', '')

        first_name, last_name = split_name(self.partner_name)
        addresses = {'billing': {
            'first_name': first_name,
            'last_name': last_name,
            'phone': self.partner_phone,
            'address_line1': self.partner_address,
            'city': self.partner_city,
            'state': self.partner_state_id.name,
            'postal_code': self.partner_zip,
            'country': self.partner_country_id.code,
        }}
        document = self._renovax_linked_document()
        if document and (partner := document.partner_shipping_id):
            first_name, last_name = split_name(partner.name or partner.parent_id.name)
            addresses['shipping'] = {
                'first_name': first_name,
                'last_name': last_name,
                'phone': partner.phone,
                'address_line1': partner.street,
                'address_line2': partner.street2,
                'city': partner.city,
                'state': partner.state_id.name,
                'postal_code': partner.zip,
                'country': partner.country_id.code,
            }

        fields_ = {}
        for address_type, address in addresses.items():
            clean = {
                key: value for key, limit in ADDRESS_LIMITS.items()
                if (value := (address.get(key) or '').strip()[:limit].strip())
            }
            # The API only takes complete addresses: keep the name and phone of the others.
            if not {'address_line1', 'city', 'postal_code', 'country'} <= clean.keys():
                clean = {k: v for k, v in clean.items() if k in ('first_name', 'last_name', 'phone')}
            if clean:
                fields_[address_type] = clean

        if name := (self.partner_name or '').strip()[:150].strip():
            fields_['customer_name'] = name
        email = (self.partner_email or '').strip()
        if len(email) <= 254 and EMAIL.fullmatch(email):
            fields_['customer_email'] = email
        return fields_

    def _send_refund_request(self):
        """Override of `payment` to refund the invoice."""
        if self.provider_code != 'renovax':
            return super()._send_refund_request()

        source_tx = self.source_transaction_id
        amount = -self.amount  # Refund transactions have a negative amount.
        payload = {}  # Everything: the API expects the amount in the currency received.
        if self.currency_id.compare_amounts(amount, source_tx.amount) < 0:
            if source_tx.renovax_received_currency != self.currency_id.name:
                raise ValidationError(_(
                    "A partial refund is only possible when the payment was received in the currency"
                    " of the order. Refund it from the RENOVAX Payments dashboard."
                ))
            payload['amount'] = f'{amount:.2f}'

        refund = self._send_api_request(
            'POST', f'/api/v1/merchant/invoices/{source_tx.provider_reference}/refund', json=payload
        )
        if refund.get('status') != 'success':
            raise ValidationError(refund.get('message') or _("RENOVAX Payments rejected the refund."))
        self.provider_reference = refund.get('provider_refund_id')
        self._set_done()

    @api.model
    def _extract_reference(self, provider_code, payment_data):
        """Override of `payment` to extract the reference from the event or the return URL."""
        if provider_code != 'renovax':
            return super()._extract_reference(provider_code, payment_data)
        return (
            payment_data.get('reference')
            or (payment_data.get('metadata') or {}).get('odoo_reference')
        )

    def _extract_amount_data(self, payment_data):
        """Override of `payment` to extract the amount and currency of the invoice."""
        if self.provider_code != 'renovax':
            return super()._extract_amount_data(payment_data)
        # In an event, `currency` is the one received and `invoice_*` is what was charged.
        return {
            'amount': float(payment_data.get('invoice_amount') or payment_data.get('amount') or 0),
            'currency_code': payment_data.get('invoice_currency') or payment_data.get('currency'),
        }

    def _apply_updates(self, payment_data):
        """Override of `payment` to update the transaction from a signed event or an invoice."""
        if self.provider_code != 'renovax':
            return super()._apply_updates(payment_data)

        invoice_id = payment_data.get('invoice_id') or payment_data.get('id')
        if invoice_id != self.provider_reference:
            _logger.warning("Ignored invoice %s for transaction %s", invoice_id, self.reference)
            return

        status = payment_data.get('status')
        if status == 'confirmed':
            if 'invoice_currency' in payment_data:
                self.renovax_received_currency = payment_data.get('currency')
            # Money received after the transaction was canceled must not be lost.
            self._set_done(extra_allowed_states=('cancel',))
        elif status in ('pending', 'authorized', 'under_review', 'receipt_review', 'held'):
            self._set_pending()
        elif status in ('partially_paid', 'partially_settled'):
            self._set_pending(state_message=_(
                "RENOVAX Payments received a partial payment. Manual review required."
            ))
        elif status in ('expired', 'failed', 'voided'):
            self._set_canceled(_("RENOVAX Payments invoice status: %s", status))
        elif status == 'refunded':
            self._renovax_register_refund()
        else:
            _logger.info("Ignored status %s for transaction %s", status, self.reference)

    def _renovax_register_refund(self):
        """Register a refund made from the RENOVAX Payments dashboard, unless Odoo made it."""
        refunds = self.child_transaction_ids.filtered(
            lambda tx: tx.operation == 'refund' and tx.state in ('pending', 'done')
        )
        missing = self.amount + sum(refunds.mapped('amount'))  # Refunds are negative.
        if self.state == 'done' and self.currency_id.compare_amounts(missing, 0) > 0:
            self._create_child_transaction(
                missing, is_refund=True, provider_reference=self.provider_reference
            )._set_done()
            self.env.ref('payment.cron_post_process_payment_tx')._trigger()
