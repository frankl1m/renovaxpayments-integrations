<?php
/**
 * RENOVAX Payments payment plugin for HikaShop.
 *
 * @package RENOVAX Payments for HikaShop
 * @license GNU/GPLv2 or later
 */
defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

require_once __DIR__ . '/lib/RenovaxPaymentsClient.php';

class plgHikashoppaymentRenovaxpayments extends hikashopPaymentPlugin
{
	public $name = 'renovaxpayments';
	public $multiple = true;
	public $doc_form = '';
	public $pluginConfig = array(
		'token' => array('RENOVAX_TOKEN', 'input'),
		'secret' => array('RENOVAX_SECRET', 'input'),
		'webhook' => array('RENOVAX_WEBHOOK', 'html', ''),
		'api_base' => array('RENOVAX_API_BASE', 'input'),
		'ttl' => array('RENOVAX_TTL', 'input'),
		'verified_status' => array('RENOVAX_PAID_STATUS', 'orderstatus'),
	);

	/** Read by renovaxpayments_end.php; empty if the invoice could not be created. */
	public $pay_url = '';

	public function __construct(&$subject, $config)
	{
		parent::__construct($subject, $config);
		Factory::getLanguage()->load('plg_hikashoppayment_renovaxpayments', __DIR__);
		$this->pluginConfig['webhook'][2] = '<code>' . htmlspecialchars(HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=' . $this->name . '&tmpl=component', ENT_QUOTES, 'UTF-8') . '</code>';
	}

	public function getPaymentDefaultValues(&$element)
	{
		$element->payment_name = 'RENOVAX Payments';
		$element->payment_description = Text::_('RENOVAX_DEFAULT_DESCRIPTION');
		$element->payment_images = '';
		$element->payment_params->api_base = 'https://payments.renovax.net';
		$element->payment_params->ttl = 15;
		$element->payment_params->verified_status = 'confirmed';
	}

	/** Without them, the customer could not pay or the payment would not be recorded. */
	public function checkPaymentDisplay(&$method, &$order)
	{
		return !empty($method->payment_params->token) && !empty($method->payment_params->secret);
	}

	/**
	 * HikaShop also calls it when the customer comes back and confirms again, with the same order:
	 * payableInvoice() returns the same invoice, or a new one if that one expired.
	 */
	public function onAfterOrderConfirm(&$order, &$methods, $method_id)
	{
		parent::onAfterOrderConfirm($order, $methods, $method_id);

		try {
			$invoice = $this->invoice($order);
			$this->pay_url = $invoice['pay_url'];
		} catch (Throwable $e) {
			$this->pay_url = '';
			$this->log_order_id = (int)$order->order_id;
			$this->writeToLog('The invoice could not be created: ' . $e->getMessage());
		}

		return $this->showPage('end');
	}

	private function invoice($order)
	{
		global $Itemid;
		$id = (int)$order->order_id;
		$item = empty($Itemid) ? '' : '&Itemid=' . (int)$Itemid;
		$page = HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=';
		$order_url = $page . 'order&task=show&cid=' . $id . $this->url_itemid;

		// HikaShop's own cancel link also cancels the order, while the payment may still be on its way.
		$config = hikashop_config();
		$cancel_url = $config->get('clean_cart') == 'order_created' ? $order_url : $page . 'checkout' . $item;

		$payload = array(
			'amount' => self::amount($order),
			'currency' => $this->currency->currency_code,
			'client_remote_id' => 'hk-' . substr(self::sign(0), 0, 10) . '-' . $id,
			'success_url' => $page . 'checkout&task=after_end&order_id=' . $id . $this->url_itemid,
			'cancel_url' => $cancel_url,
			'order_url' => $order_url,
			'expires_in_minutes' => min(1440, max(1, (int)($this->payment_params->ttl ?? 15) ?: 15)),
			'metadata' => array('hk_order_id' => (string)$id, 'hk_key' => self::sign($id)),
		);

		// HikaShop leaves a list here after sending the order e-mail.
		$email = !empty($order->customer->user_email) ? (array)$order->customer->user_email : array($this->user->user_email ?? '');
		$payload += RenovaxPaymentsClient::buyerFields(
			reset($email),
			self::address($order->cart->billing_address ?? null),
			self::address($order->cart->shipping_address ?? null)
		);

		$client = new RenovaxPaymentsClient($this->payment_params->api_base ?? '', $this->payment_params->token ?? '', 'RenovaxHikaShop/1.0');

		return $client->payableInvoice($payload);
	}

	private static function address($address)
	{
		if(!is_object($address))
			return array();
		$zone = function($value, $field) {
			return is_object($value) ? (string)($value->$field ?? '') : '';
		};

		return array(
			'first_name' => $address->address_firstname ?? '',
			'last_name' => $address->address_lastname ?? '',
			'phone' => $address->address_telephone ?? '',
			'address_line1' => $address->address_street ?? '',
			'address_line2' => $address->address_street2 ?? '',
			'city' => $address->address_city ?? '',
			'state' => $zone($address->address_state ?? null, 'zone_name'),
			'postal_code' => $address->address_post_code ?? '',
			'country' => $zone($address->address_country ?? null, 'zone_code_2'),
		);
	}

	private static function amount($order)
	{
		return number_format((float)$order->order_full_price, 2, '.', '');
	}

	/** Ties an invoice to an order of this site: another site of the same merchant has the same order numbers. */
	private static function sign($order_id)
	{
		return hash_hmac('sha256', 'renovaxpayments|' . (int)$order_id, (string)Factory::getApplication()->get('secret'));
	}

	/**
	 * Webhook. Answers 200 only once the order is saved; with a 503, RENOVAX Payments tries again for about three days.
	 */
	public function onPaymentNotification(&$statuses)
	{
		if(($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
			$this->answer(405, 'method_not_allowed');

		$secrets = $this->secrets();
		if(!$secrets)
			$this->answer(500, 'webhook_secret_not_configured');

		$body = (string)file_get_contents('php://input');
		$event = null;
		foreach($secrets as $secret) {
			$event = RenovaxPaymentsClient::verifyWebhook($body, $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] ?? '', $secret);
			if($event !== null)
				break;
		}
		if($event === null)
			$this->answer(401, 'invalid_signature');

		$order_id = (int)($event['metadata']['hk_order_id'] ?? 0);
		$partial = in_array($event['event_type'] ?? '', array('invoice.partial', 'invoice.partial_settled'), true);

		// An expired invoice needs nothing: the order is still unpaid and the customer can try again.
		if(!$order_id || (!$partial && !RenovaxPaymentsClient::isPaid($event)))
			$this->answer(200, 'ignored');

		ignore_user_abort(true);
		$this->log_order_id = $order_id;

		// Two notifications of one order are handled one after the other.
		$lock = $this->db->quote('renovax_' . substr(self::sign($order_id), 0, 40));
		$code = 200;
		try {
			if((int)$this->db->setQuery('SELECT GET_LOCK(' . $lock . ', 30)')->loadResult() !== 1)
				throw new RuntimeException('another notification is still being processed');
			if(!hash_equals(self::sign($order_id), (string)($event['metadata']['hk_key'] ?? '')))
				throw new RuntimeException('the invoice belongs to another site');
			$order = $this->getOrder($order_id);
			if(empty($order->order_id))
				throw new RuntimeException('the order does not exist');

			if($partial)
				$this->partial($order, $event);
			else
				$this->paid($order, $event);
		} catch (Throwable $e) {
			$this->writeToLog('Webhook of the invoice ' . self::text($event, 'invoice_id') . ': ' . $e->getMessage());
			$code = 503;
		}
		$this->db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();

		$this->answer($code, $code === 200 ? '' : 'processing_failed');
	}

	private function paid($order, array $event)
	{
		$invoice_id = self::text($event, 'invoice_id');
		$mark = 'RENOVAX Payments paid ' . $invoice_id;
		if($this->noted($order, $mark))
			return;

		$currency = hikashop_get('class.currency')->get((int)$order->order_currency_id);
		$amount = self::amount($order);
		$paid = array(self::text($event, 'invoice_amount'), self::text($event, 'invoice_currency'));
		$received = array(self::text($event, 'amount_received'), self::text($event, 'currency'), self::text($event, 'tx_hash') ?: '-');

		$config = hikashop_config();
		$unpaid = array_map('trim', explode(',', $config->get('order_unpaid_statuses', 'created')));
		$unpaid[] = $config->get('order_created_status', 'created');

		if(!in_array($order->order_status, $unpaid, true)) {
			$this->note($order, $mark, vsprintf(Text::_('RENOVAX_UNEXPECTED'), array_merge($paid, $received)));
			return;
		}
		if(!RenovaxPaymentsClient::covers($event, $amount, $currency->currency_code)) {
			$this->note($order, $mark, vsprintf(Text::_('RENOVAX_MISMATCH'), array_merge($paid, array($amount, $currency->currency_code), $received)));
			return;
		}

		$this->pluginParams((int)$order->order_payment_id);
		$status = !empty($this->plugin_params->verified_status) ? $this->plugin_params->verified_status : 'confirmed';
		$text = vsprintf(Text::_('RENOVAX_PAID'), array_merge($paid, $received));
		$history = (object)array('notified' => 1, 'amount' => implode(' ', $paid), 'data' => $mark . '<br/>' . $text);
		$params = (object)array('renovax_invoice_id' => $invoice_id);
		$id = (int)$order->order_id;
		try {
			$this->modifyOrder($id, $status, $history, $this->email($order, $text), $params);
		} catch (Throwable $e) {
			$this->writeToLog('Order ' . $id . ': ' . $e->getMessage()); // usually an e-mail, sent after saving
		}

		// HikaShop does not say whether another plugin refused the change.
		if(!$this->noted($order, $mark))
			throw new RuntimeException('HikaShop did not save the order');
	}

	private function partial($order, array $event)
	{
		$invoice_id = self::text($event, 'invoice_id');
		$received = self::text($event, 'amount_received');
		$mark = 'RENOVAX Payments partial ' . $invoice_id . ' (' . $received . ')';

		// It may arrive after the payment was completed.
		if($this->noted($order, $mark) || $this->noted($order, 'RENOVAX Payments paid ' . $invoice_id))
			return;

		$this->note($order, $mark, sprintf(Text::_('RENOVAX_PARTIAL'), $received, self::text($event, 'currency'), self::text($event, 'invoice_amount'), self::text($event, 'invoice_currency')));
	}

	/** Note in the order history and e-mail for the merchant; the order keeps its status. */
	private function note($order, $mark, $text)
	{
		$record = (object)array('order_id' => (int)$order->order_id, 'order_status' => $order->order_status);
		$record->history = (object)array(
			'history_reason' => Text::_('AUTOMATIC_PAYMENT_NOTIFICATION'),
			'history_notified' => 0,
			'history_payment_method' => $this->name,
			'history_type' => 'payment',
			'history_data' => $mark . '<br/>' . $text,
		);
		if(!hikashop_get('class.history')->addRecord($record))
			throw new RuntimeException('the note could not be saved');

		try {
			$none = false;
			$this->modifyOrder($none, null, null, $this->email($order, $text));
		} catch (Throwable $e) {
			$this->writeToLog('The e-mail to the merchant could not be sent: ' . $e->getMessage());
		}
	}

	private function noted($order, $mark)
	{
		return (bool)$this->db->setQuery('SELECT COUNT(*) FROM ' . hikashop_table('history') . ' WHERE history_order_id = ' . (int)$order->order_id . ' AND SUBSTRING_INDEX(history_data, \'<br/>\', 1) = ' . $this->db->quote($mark))->loadResult();
	}

	private function email($order, $text)
	{
		return (object)array(
			'subject' => Text::sprintf('RENOVAX_MAIL_SUBJECT', $order->order_number),
			'body' => html_entity_decode($text, ENT_QUOTES, 'UTF-8') . "\r\n\r\n" . HIKASHOP_LIVE . 'administrator/index.php?option=com_hikashop&ctrl=order&task=edit&order_id=' . (int)$order->order_id,
		);
	}

	/** Text of the event for the order history, which is shown as HTML. */
	private static function text(array $event, $key)
	{
		return is_scalar($event[$key] ?? null) ? htmlspecialchars((string)$event[$key], ENT_QUOTES, 'UTF-8') : '';
	}

	/** Secrets of every RENOVAX Payments method, also unpublished ones: their orders can still be paid. */
	private function secrets()
	{
		$this->db->setQuery('SELECT payment_params FROM ' . hikashop_table('payment') . ' WHERE payment_type = ' . $this->db->quote($this->name));
		$secrets = array();
		foreach((array)$this->db->loadColumn() as $row) {
			$params = hikashop_unserialize($row);
			if(!empty($params->secret))
				$secrets[] = $params->secret;
		}

		return array_unique($secrets);
	}

	private function answer($code, $message)
	{
		while(ob_get_level())
			ob_end_clean();
		http_response_code($code);
		header('Content-Type: application/json');
		echo json_encode($code === 200 ? array('ok' => true) : array('error' => $message));
		Factory::getApplication()->close();
	}
}
