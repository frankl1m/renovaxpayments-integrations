<?php
namespace Opencart\Admin\Controller\Extension\Renovaxpayments\Payment;
/**
 * RENOVAX Payments settings.
 */
class Renovaxpayments extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/renovaxpayments/payment/renovaxpayments';

	private const DEFAULTS = [
		'api_base'         => 'https://payments.renovax.net',
		'token'            => '',
		'secret'           => '',
		'ttl'              => 15,
		'order_status_id'  => 2,
		'review_status_id' => 1,
		'geo_zone_id'      => 0,
		'status'           => 0,
		'sort_order'       => 0
	];

	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$user_token = 'user_token=' . $this->session->data['user_token'];

		$data['back'] = $this->url->link('marketplace/extension', $user_token . '&type=payment');
		$data['save'] = $this->url->link(self::ROUTE . '.save', $user_token);

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $user_token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $user_token)]
		];

		foreach (self::DEFAULTS as $key => $default) {
			$setting = 'payment_renovaxpayments_' . $key;

			$data[$setting] = $this->config->has($setting) ? $this->config->get($setting) : $default;
		}

		$data['webhook'] = HTTP_CATALOG . 'index.php?route=' . self::ROUTE . '.webhook';

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function save(): void {
		$this->load->language(self::ROUTE);

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = [];

		foreach (self::DEFAULTS as $key => $default) {
			$post[$key] = trim((string)($this->request->post['payment_renovaxpayments_' . $key] ?? $default));
		}

		if (!preg_match('#^https?://#i', $post['api_base'])) {
			$json['error']['api-base'] = $this->language->get('error_api_base');
		}

		if ($post['token'] === '') {
			$json['error']['token'] = $this->language->get('error_token');
		}

		if ($post['secret'] === '') {
			$json['error']['secret'] = $this->language->get('error_secret');
		}

		// With the same status, an order waiting for review could not be told from a paid one.
		if ((int)$post['order_status_id'] === (int)$post['review_status_id']) {
			$json['error']['review-status'] = $this->language->get('error_review_status');
		}

		if (!$json) {
			$post['ttl'] = min(1440, max(1, (int)$post['ttl']));

			$setting = [];

			foreach ($post as $key => $value) {
				$setting['payment_renovaxpayments_' . $key] = $value;
			}

			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_renovaxpayments', $setting);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Creates the key that ties each invoice to this shop. It has its own setting code, so it
	 * outlives an uninstall and the invoices that are still open keep working.
	 */
	public function install(): void {
		$this->load->model('setting/setting');

		if (!$this->model_setting_setting->getValue('renovaxpayments_shop_key')) {
			$this->model_setting_setting->editSetting('renovaxpayments', ['renovaxpayments_shop_key' => bin2hex(random_bytes(32))]);
		}
	}
}
