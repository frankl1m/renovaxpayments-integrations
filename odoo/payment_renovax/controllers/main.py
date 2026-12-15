import hashlib
import hmac
import json

from werkzeug.exceptions import BadRequest, Forbidden, ServiceUnavailable

from odoo import http
from odoo.exceptions import ValidationError
from odoo.http import request

from odoo.addons.payment.logging import get_payment_logger


_logger = get_payment_logger(__name__)


class RenovaxController(http.Controller):
    _return_url = '/payment/renovax/return'
    _webhook_url = '/payment/renovax/webhook'

    @http.route(_return_url, type='http', auth='public', methods=['GET'], csrf=False, save_session=False)
    def renovax_return_from_checkout(self, **data):
        """Read the invoice from the API, in case the customer comes back before the webhook.

        Nothing in the URL is trusted except the reference used to find the transaction.
        """
        tx_sudo = request.env['payment.transaction'].sudo()._search_by_reference('renovax', data)
        if tx_sudo.provider_reference:
            try:
                invoice = tx_sudo._send_api_request(
                    'GET', f'/api/v1/merchant/invoices/{tx_sudo.provider_reference}'
                )
                tx_sudo._process('renovax', invoice)
            except ValidationError:
                _logger.error("Unable to read the invoice of transaction %s", tx_sudo.reference)
        return request.redirect('/payment/status')

    @http.route(_webhook_url, type='http', auth='public', methods=['POST'], csrf=False, save_session=False)
    def renovax_webhook(self):
        """Process a signed event. A 503 answer is retried for days; three 404 would disable the webhook."""
        raw_body = request.httprequest.data
        try:
            event = json.loads(raw_body)
            reference = (event.get('metadata') or {}).get('odoo_reference')
        except (ValueError, AttributeError) as error:
            raise BadRequest() from error
        if not reference:
            return request.make_json_response({'ignored': 'unrelated_invoice'})

        tx_sudo = request.env['payment.transaction'].sudo()._search_by_reference('renovax', event)
        if not tx_sudo:
            raise ServiceUnavailable()
        self._verify_signature(raw_body, tx_sudo)

        _logger.info("received %s for transaction %s", event.get('event_type'), tx_sudo.reference)
        tx_sudo._process('renovax', event)
        return request.make_json_response({'ok': True})

    @staticmethod
    def _verify_signature(raw_body, tx_sudo):
        """Each company has its own provider record, so its own secret."""
        secret = tx_sudo.provider_id.renovax_webhook_secret
        received = request.httprequest.headers.get('X-Renovax-Signature', '').removeprefix('sha256=')
        expected = hmac.new((secret or '').encode(), raw_body, hashlib.sha256).hexdigest()
        if not secret or not hmac.compare_digest(received.encode(), expected.encode()):
            _logger.warning("received an event with an invalid signature")
            raise Forbidden()
