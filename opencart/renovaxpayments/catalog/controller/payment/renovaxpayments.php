<?php
namespace Opencart\Catalog\Controller\Extension\Renovaxpayments\Payment;

require_once(DIR_EXTENSION . 'renovaxpayments/system/library/RenovaxPaymentsClient.php');

/**
 * RENOVAX Payments: checkout button, invoice, return to the shop, order details and webhook.
 *
 * The order keeps status 0 ("missing order") until a payment arrives, as OpenCart does with any order that was
 * not placed yet: the customer can still change the cart, and stock and e-mails wait for the payment.
 */
class Renovaxpayments extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/renovaxpayments/payment/renovaxpayments';

	public function index(): string {
		$this->load->language(self::ROUTE);

		$data['language'] = $this->config->get('config_language');

		return $this->load->view(self::ROUTE, $data);
	}

	/** Creates the invoice of the order and answers with its payment page. */
	public function confirm(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('checkout/order');

		$order_id = (int)($this->session->data['order_id'] ?? 0);
		$order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];

		if (!$order_info) {
			$json['error'] = $this->language->get('error_order');
		} elseif (($this->session->data['payment_method']['code'] ?? '') != 'renovaxpayments.renovaxpayments') {
			$json['error'] = $this->language->get('error_payment_method');
		} elseif ($order_info['order_status_id']) {
			// OpenCart would keep using this order, whatever is in the cart now.
			unset($this->session->data['order_id']);

			$json['error'] = sprintf($this->language->get('error_already'), $order_id);
		} else {
			try {
				$json['redirect'] = $this->invoice($order_info)['pay_url'];
			} catch (\Throwable $e) {
				$this->log->write('RENOVAX Payments, order ' . $order_id . ': ' . $e->getMessage());

				$json['error'] = $this->language->get('error_payment');
			}
		}

		$this->json(200, $json);
	}

	/**
	 * Landing page after paying or cancelling. OpenCart's session cookie is SameSite=Strict, so the browser
	 * does not send it when coming from another site: without this step the customer would lose the session.
	 */
	public function back(): void {
		$this->load->language(self::ROUTE);

		$route = isset($this->request->get['paid']) ? 'checkout/success' : 'checkout/checkout';
		$url = htmlspecialchars($this->url->link($route, 'language=' . $this->config->get('config_language'), true), ENT_QUOTES, 'UTF-8');

		$this->keepSession();

		$this->response->setOutput('<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="robots" content="noindex"><meta http-equiv="refresh" content="0;url=' . $url . '"><title>RENOVAX Payments</title></head><body><a href="' . $url . '">' . $this->language->get('text_back') . '</a></body></html>');
	}

	/**
	 * Read-only page behind the "Order details" button of the payment page: OpenCart does not show an order that
	 * is not paid yet, nor any order to a guest. The signed link is the only key, so it must not show personal data.
	 */
	public function details(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('checkout/order');

		$order_id = (int)($this->request->get['order_id'] ?? 0);
		$token = $this->request->get['token'] ?? '';
		$order_info = is_string($token) && hash_equals($this->sign('details', $order_id), $token) ? $this->model_checkout_order->getOrder($order_id) : [];

		$this->keepSession();

		if (!$order_info) {
			http_response_code(404);

			return;
		}

		$price = fn(float $value): string => $this->currency->format($value, $order_info['currency_code'], (float)$order_info['currency_value']);

		$data['store'] = $order_info['store_name'];
		$data['heading'] = sprintf($this->language->get('text_details'), $order_id);
		$data['lang'] = $this->language->get('code');
		$data['direction'] = $this->language->get('direction');
		$data['products'] = [];
		$data['totals'] = [];

		foreach ($order_info['products'] as $product) {
			$options = [];

			foreach ($this->model_checkout_order->getOptions($order_id, (int)$product['order_product_id']) as $option) {
				// The other types are written or uploaded by the customer.
				if (in_array($option['type'], ['select', 'radio', 'checkbox'])) {
					$options[] = $option['name'] . ': ' . $option['value'];
				}
			}

			$data['products'][] = [
				'name'     => $product['name'],
				'options'  => $options,
				'quantity' => $product['quantity'],
				'total'    => $price((float)$product['total'] + ($this->config->get('config_tax') ? (float)$product['tax'] * (int)$product['quantity'] : 0))
			];
		}

		foreach ($order_info['totals'] as $total) {
			$data['totals'][] = ['title' => $total['title'], 'text' => $price((float)$total['value'])];
		}

		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->addHeader('Referrer-Policy: same-origin');
		$this->response->setOutput($this->load->view(self::ROUTE . '_details', $data));
	}

	/**
	 * Answers 200 only once the order is saved; with a 503, RENOVAX Payments tries again for about three days.
	 */
	public function webhook(): void {
		if (($this->request->server['REQUEST_METHOD'] ?? '') != 'POST') {
			$this->json(405, ['error' => 'method_not_allowed']);

			return;
		}

		$secret = $this->setting('secret');

		if ($secret === '') {
			$this->json(500, ['error' => 'webhook_secret_not_configured']);

			return;
		}

		$event = \RenovaxPaymentsClient::verifyWebhook((string)file_get_contents('php://input'), $this->request->server['HTTP_X_RENOVAX_SIGNATURE'] ?? '', $secret);

		if ($event === null) {
			$this->json(401, ['error' => 'invalid_signature']);

			return;
		}

		$order_id = (int)($event['metadata']['oc_order_id'] ?? 0);
		$partial = in_array($event['event_type'] ?? '', ['invoice.partial', 'invoice.partial_settled']);

		// An expired invoice needs nothing: the order was never placed, and the customer can still pay it.
		if (!$order_id || (!$partial && !\RenovaxPaymentsClient::isPaid($event))) {
			$this->json(200, ['ok' => true, 'ignored' => true]);

			return;
		}

		ignore_user_abort(true);

		$this->load->language(self::ROUTE);

		// Two notifications of one order are handled one after the other.
		$lock = "'renovax_" . substr($this->sign('lock', $order_id), 0, 40) . "'";

		try {
			if ($this->db->query("SELECT GET_LOCK(" . $lock . ", 30) AS `ok`")->row['ok'] != 1) {
				throw new \RuntimeException('another notification is still being processed');
			}

			// Another shop of the same merchant has orders with these same numbers.
			if (!hash_equals($this->sign('order', $order_id), (string)($event['metadata']['oc_key'] ?? ''))) {
				throw new \RuntimeException('the invoice belongs to another shop');
			}

			$this->load->model('checkout/order');

			$order_info = $this->model_checkout_order->getOrder($order_id);

			if (!$order_info) {
				throw new \RuntimeException('the order does not exist');
			}

			if ($partial) {
				$this->partial($order_info, $event);
			} else {
				$this->paid($order_info, $event);
			}

			$this->json(200, ['ok' => true]);
		} catch (\Throwable $e) {
			$this->log->write('RENOVAX Payments webhook, order ' . $order_id . ', invoice ' . $this->text($event, 'invoice_id') . ': ' . $e->getMessage());

			$this->json(503, ['error' => 'processing_failed']);
		}

		$this->db->query("SELECT RELEASE_LOCK(" . $lock . ")");
	}

	/**
	 * @param array<string, mixed> $order_info
	 * @param array<string, mixed> $event
	 */
	private function paid(array $order_info, array $event): void {
		$mark = 'RENOVAX Payments paid ' . $this->text($event, 'invoice_id');

		if ($this->noted($order_info, $mark)) {
			return;
		}

		$paid = [$this->text($event, 'invoice_amount'), $this->text($event, 'invoice_currency')];
		$received = [$this->text($event, 'amount_received'), $this->text($event, 'currency'), $this->text($event, 'tx_hash') ?: '-'];
		$amount = $this->amount($order_info);
		$open = in_array((int)$order_info['order_status_id'], [0, (int)$this->config->get('payment_renovaxpayments_review_status_id')]);

		if (!$open) {
			$this->note($order_info, $mark . "\n" . vsprintf($this->language->get('text_unexpected'), array_merge($paid, $received)));
		} elseif (!\RenovaxPaymentsClient::covers($event, $amount, $order_info['currency_code'])) {
			$this->note($order_info, $mark . "\n" . vsprintf($this->language->get('text_mismatch'), array_merge($paid, [$amount, $order_info['currency_code']], $received)));
		} else {
			$this->model_checkout_order->addHistory((int)$order_info['order_id'], (int)$this->config->get('payment_renovaxpayments_order_status_id'), $mark . "\n" . vsprintf($this->language->get('text_paid'), array_merge($paid, $received)), true);
		}
	}

	/**
	 * @param array<string, mixed> $order_info
	 * @param array<string, mixed> $event
	 */
	private function partial(array $order_info, array $event): void {
		$invoice_id = $this->text($event, 'invoice_id');
		$received = $this->text($event, 'amount_received');
		$mark = 'RENOVAX Payments partial ' . $invoice_id . ' (' . $received . ')';

		// It may arrive after the payment was completed.
		if ($this->noted($order_info, $mark) || $this->noted($order_info, 'RENOVAX Payments paid ' . $invoice_id)) {
			return;
		}

		$this->note($order_info, $mark . "\n" . sprintf($this->language->get('text_partial'), $received, $this->text($event, 'currency'), $this->text($event, 'invoice_amount'), $this->text($event, 'invoice_currency')));
	}

	/**
	 * Note for the merchant, not for the customer.
	 *
	 * @param array<string, mixed> $order_info
	 */
	private function note(array $order_info, string $comment): void {
		$order_status_id = (int)$order_info['order_status_id'];

		if (!$order_status_id) {
			$order_status_id = (int)$this->config->get('payment_renovaxpayments_review_status_id');

			// The first status sends the order e-mail with its comment, so the note goes in a second one.
			$this->model_checkout_order->addHistory((int)$order_info['order_id'], $order_status_id);
		}

		$this->model_checkout_order->addHistory((int)$order_info['order_id'], $order_status_id, $comment);
	}

	/**
	 * @param array<string, mixed> $order_info
	 */
	private function noted(array $order_info, string $mark): bool {
		return (bool)$this->db->query("SELECT 1 FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int)$order_info['order_id'] . "' AND SUBSTRING_INDEX(`comment`, '\\n', 1) = '" . $this->db->escape($mark) . "' LIMIT 1")->num_rows;
	}

	/**
	 * @param array<string, mixed> $order_info
	 *
	 * @return array<string, mixed>
	 */
	private function invoice(array $order_info): array {
		$order_id = (int)$order_info['order_id'];
		$language = '&language=' . $this->config->get('config_language');

		$payload = [
			'amount'             => $this->amount($order_info),
			'currency'           => $order_info['currency_code'],
			'client_remote_id'   => 'oc-' . substr($this->sign('shop', 0), 0, 10) . '-' . $order_id,
			'success_url'        => $this->url->link(self::ROUTE . '.back', 'paid=1' . $language, true),
			'cancel_url'         => $this->url->link(self::ROUTE . '.back', $language, true),
			'order_url'          => $this->url->link(self::ROUTE . '.details', 'order_id=' . $order_id . '&token=' . $this->sign('details', $order_id) . $language, true),
			'expires_in_minutes' => min(1440, max(1, (int)($this->config->get('payment_renovaxpayments_ttl') ?: 15))),
			'metadata'           => ['oc_order_id' => (string)$order_id, 'oc_key' => $this->sign('order', $order_id)]
		];

		$billing = $this->address($order_info, 'payment');

		// OpenCart does not ask for a payment address by default.
		foreach (['first_name' => 'firstname', 'last_name' => 'lastname'] as $key => $field) {
			$billing[$key] = $billing[$key] ?: $this->decode($order_info[$field]);
		}

		// A digital order has no shipping address.
		$shipping = $order_info['shipping_address_1'] ? $this->address($order_info, 'shipping') : [];

		$client = new \RenovaxPaymentsClient($this->setting('api_base'), $this->setting('token'), 'RenovaxOpenCart/1.0 OpenCart/' . VERSION);

		return $client->payableInvoice($payload + \RenovaxPaymentsClient::buyerFields($order_info['email'], $billing, $shipping));
	}

	/**
	 * @param array<string, mixed> $order_info
	 *
	 * @return array<string, string>
	 */
	private function address(array $order_info, string $type): array {
		return array_map([$this, 'decode'], [
			'first_name'    => $order_info[$type . '_firstname'],
			'last_name'     => $order_info[$type . '_lastname'],
			'phone'         => $order_info['telephone'],
			'address_line1' => $order_info[$type . '_address_1'],
			'address_line2' => $order_info[$type . '_address_2'],
			'city'          => $order_info[$type . '_city'],
			'state'         => $order_info[$type . '_zone'],
			'postal_code'   => $order_info[$type . '_postcode'],
			'country'       => $order_info[$type . '_iso_code_2']
		]);
	}

	/**
	 * Order total in the currency of the order.
	 *
	 * @param array<string, mixed> $order_info
	 */
	private function amount(array $order_info): string {
		return number_format((float)$this->currency->format((float)$order_info['total'], $order_info['currency_code'], (float)$order_info['currency_value'], false), 2, '.', '');
	}

	/** Signature with the key of this shop: neither another shop nor a visitor can make it. */
	private function sign(string $use, int $order_id): string {
		$key = (string)$this->config->get('renovaxpayments_shop_key');

		if ($key === '') {
			throw new \RuntimeException('RENOVAX Payments: install it again from Extensions > Extensions > Payments.');
		}

		return hash_hmac('sha256', $use . '|' . $order_id, $key);
	}

	private function setting(string $key): string {
		return trim($this->decode($this->config->get('payment_renovaxpayments_' . $key)));
	}

	/** OpenCart saves form values with HTML entities. */
	private function decode(?string $value): string {
		return html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8');
	}

	/**
	 * Text of the event for the order history, which is shown as HTML.
	 *
	 * @param array<string, mixed> $event
	 */
	private function text(array $event, string $key): string {
		return is_scalar($event[$key] ?? null) ? htmlspecialchars((string)$event[$key], ENT_QUOTES, 'UTF-8') : '';
	}

	/** Opened from another site, OpenCart has just started an empty session: it must not replace the customer's. */
	private function keepSession(): void {
		header_remove('Set-Cookie');
	}

	/**
	 * @param array<string, mixed> $json
	 */
	private function json(int $code, array $json): void {
		http_response_code($code);

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}
