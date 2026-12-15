<?php
namespace Opencart\Catalog\Model\Extension\Renovaxpayments\Payment;
/**
 * Can be called from $this->load->model('extension/renovaxpayments/payment/renovaxpayments');
 */
class Renovaxpayments extends \Opencart\System\Engine\Model {
	/**
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, mixed>
	 */
	public function getMethods(array $address = []): array {
		$this->load->language('extension/renovaxpayments/payment/renovaxpayments');

		if ($this->cart->hasSubscription()) {
			return [];
		}

		// Without any of them, the customer could not pay or the payment would not be recorded.
		foreach (['payment_renovaxpayments_token', 'payment_renovaxpayments_secret', 'renovaxpayments_shop_key'] as $key) {
			if (!$this->config->get($key)) {
				return [];
			}
		}

		if ($this->config->get('config_checkout_payment_address') && $this->config->get('payment_renovaxpayments_geo_zone_id')) {
			$this->load->model('localisation/geo_zone');

			if (!$this->model_localisation_geo_zone->getGeoZone((int)$this->config->get('payment_renovaxpayments_geo_zone_id'), (int)$address['country_id'], (int)$address['zone_id'])) {
				return [];
			}
		}

		return [
			'code'       => 'renovaxpayments',
			'name'       => $this->language->get('heading_title'),
			'option'     => [
				'renovaxpayments' => [
					'code' => 'renovaxpayments.renovaxpayments',
					'name' => $this->language->get('text_method')
				]
			],
			'sort_order' => $this->config->get('payment_renovaxpayments_sort_order')
		];
	}
}
