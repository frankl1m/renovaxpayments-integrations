from odoo import fields, models
from odoo.tools import urls


class PaymentProvider(models.Model):
    _inherit = 'payment.provider'

    code = fields.Selection(
        selection_add=[('renovax', "RENOVAX Payments")], ondelete={'renovax': 'set default'}
    )
    renovax_api_url = fields.Char(
        string="RENOVAX API URL",
        default='https://payments.renovax.net',
        required_if_provider='renovax',
        groups='base.group_system',
    )
    renovax_bearer_token = fields.Char(
        string="RENOVAX Bearer Token",
        required_if_provider='renovax',
        copy=False,
        groups='base.group_system',
    )
    renovax_webhook_secret = fields.Char(
        string="RENOVAX Webhook Secret",
        required_if_provider='renovax',
        copy=False,
        groups='base.group_system',
    )

    # === COMPUTE METHODS === #

    def _compute_feature_support_fields(self):
        """Override of `payment` to enable refunds."""
        super()._compute_feature_support_fields()
        self.filtered(lambda p: p.code == 'renovax').support_refund = 'partial'

    # === CRUD METHODS === #

    def _get_default_payment_method_codes(self):
        """Override of `payment` to return the default payment method codes."""
        self.ensure_one()
        if self.code != 'renovax':
            return super()._get_default_payment_method_codes()
        return {'renovax'}

    # === REQUEST HELPERS === #

    def _build_request_url(self, endpoint, **kwargs):
        """Override of `payment` to build the request URL."""
        if self.code != 'renovax':
            return super()._build_request_url(endpoint, **kwargs)
        return urls.urljoin(self.renovax_api_url, endpoint)

    def _build_request_headers(self, *args, **kwargs):
        """Override of `payment` to build the request headers."""
        if self.code != 'renovax':
            return super()._build_request_headers(*args, **kwargs)
        return {
            'Accept': 'application/json',
            'Authorization': f'Bearer {self.renovax_bearer_token}',
            'User-Agent': 'RenovaxOdoo/1.0',
        }

    def _parse_response_error(self, response):
        """Override of `payment` to parse the error message."""
        if self.code != 'renovax':
            return super()._parse_response_error(response)
        data = response.json()
        return data.get('message') or data.get('error') or ''
