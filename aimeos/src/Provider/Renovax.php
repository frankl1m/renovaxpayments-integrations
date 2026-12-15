<?php

namespace Aimeos\MShop\Service\Provider\Payment;

use Aimeos\MShop;
use Aimeos\MShop\Order\Item\Base as Status;
use Aimeos\MShop\Order\Item\Iface as Order;
use Aimeos\MShop\Order\Item\Service\Iface as OrderService;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RenovaxPaymentsClient;
use RuntimeException;

/** Payment service: in the Aimeos admin use "Renovax" as the provider of a service of type "payment". */
class Renovax extends Base implements Iface
{
    /** Attributes of this type are not shown to the customer. */
    private const ATTR = 'hidden/renovax';

    private array $beConfig = [
        'renovax.token' => [
            'code' => 'renovax.token', 'internalcode' => 'renovax.token', 'required' => true,
            'label' => 'Bearer Token (RENOVAX Payments > Merchants > Edit > API Tokens)',
        ],
        'renovax.webhook_secret' => [
            'code' => 'renovax.webhook_secret', 'internalcode' => 'renovax.webhook_secret', 'required' => true,
            'label' => 'Webhook Secret (on the same page; set there the webhook URL https://YOUR-STORE/renovax/webhook)',
        ],
        'renovax.ttl' => [
            'code' => 'renovax.ttl', 'internalcode' => 'renovax.ttl', 'required' => false, 'type' => 'int', 'default' => 15,
            'label' => 'Minutes to pay, from 1 to 1440',
        ],
        'renovax.api_base' => [
            'code' => 'renovax.api_base', 'internalcode' => 'renovax.api_base', 'required' => false,
            'label' => 'API URL', 'default' => 'https://payments.renovax.net',
        ],
    ];

    public function getConfigBE(): array
    {
        return $this->getConfigItems($this->beConfig);
    }

    public function checkConfigBE(array $attributes): array
    {
        return array_merge(parent::checkConfigBE($attributes), $this->checkConfig($this->beConfig, $attributes));
    }

    public function isImplemented(int $what): bool
    {
        return $what === self::FEAT_REFUND;
    }

    public function process(Order $order, array $params = []): ?\Aimeos\MShop\Common\Helper\Form\Iface
    {
        $service = $this->serviceOf($order);
        $payload = [
            'amount'             => $this->getAmount($order->getPrice()),
            'currency'           => $order->getPrice()->getCurrencyId(),
            'client_remote_id'   => 'aimeos-'.$order->getId(),
            'success_url'        => (string) $this->getConfigValue('payment.url-success', ''),
            'cancel_url'         => (string) $this->getConfigValue(['payment.url-cancel', 'payment.url-success'], ''),
            'expires_in_minutes' => max(1, min(1440, (int) $this->getConfigValue('renovax.ttl', 15) ?: 15)),
            'metadata'           => [
                'aimeos_site'      => $this->context()->locale()->getSiteItem()->getCode(),
                'aimeos_service'   => $this->getServiceItem()->getCode(),
                'aimeos_order_id'  => (string) $order->getId(),
                'aimeos_order_key' => $this->key((string) $order->getId()),
            ],
        ];
        if ($order->getCustomerId() && app('router')->has('aimeos_shop_account')) {
            $payload['order_url'] = airoute('aimeos_shop_account');
        }
        $billing = $this->address($order, 'payment');

        try {
            $invoice = $this->client()->payableInvoice($payload + RenovaxPaymentsClient::buyerFields(
                $billing['email'] ?? '', $billing, $this->address($order, 'delivery')
            ));
        } catch (RuntimeException $e) {
            $this->log($e->getMessage());

            throw new MShop\Service\Exception('The payment could not be started. Please try again or choose another method.');
        }
        $this->remember($service, 'invoice', $invoice['id']);

        return new MShop\Common\Helper\Form\Standard($invoice['pay_url'], 'GET', []);
    }

    /** Only with the result of updatePush(): the customer coming back does not prove a payment. */
    public function updatePush(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $event = RenovaxPaymentsClient::verifyWebhook(
            (string) $request->getBody(), $request->getHeaderLine('X-Renovax-Signature'), $this->getConfigValue('renovax.webhook_secret', '')
        );
        if ($event === null) {
            return $this->answer($response, 401, 'invalid_signature');
        }
        $id = (string) ($event['metadata']['aimeos_order_id'] ?? '');
        if ($id === '' || ! hash_equals($this->key($id), (string) ($event['metadata']['aimeos_order_key'] ?? ''))) {
            return $this->answer($response, 200, 'not_an_order_of_this_shop');
        }

        return $this->answer($response, 200, Cache::lock('renovax.order.'.$id, 60)->block(10, fn () => $this->apply($id, $event)));
    }

    /** The admin panel always gives the amount. An exception is shown there and the refund is not recorded. */
    public function refund(Order $order, ?\Aimeos\MShop\Price\Item\Iface $price = null): Order
    {
        $service  = $this->serviceOf($order);
        $currency = $order->getPrice()->getCurrencyId();
        $received = (string) $this->remembered($service, 'currency');
        $full     = $price === null || (float) $this->getAmount($price) > (float) $this->getAmount($order->getPrice()) - 0.005;

        if (! $full && strtoupper($received) !== strtoupper($currency)) {
            throw new MShop\Service\Exception(sprintf(
                'RENOVAX Payments: not refunded. The customer paid in %1$s, not in %2$s, so only the full amount can be refunded here. Make the partial refund in the RENOVAX Payments panel.',
                $received, $currency
            ));
        }
        try {
            $this->client()->refund((string) $this->remembered($service, 'invoice'), $full ? null : $this->getAmount($price));
        } catch (RuntimeException $e) {
            throw new MShop\Service\Exception('RENOVAX Payments: not refunded. '.$e->getMessage());
        }

        // "Refunded" puts the products back in stock, so a partial refund keeps the status.
        return $full ? $order->setStatusPayment(Status::PAY_REFUND) : $order;
    }

    private function apply(string $id, array $event): string
    {
        $order   = MShop::create($this->context(), 'order')->get($id, ['order/service', 'order/product', 'order/coupon']);
        $service = $this->serviceOf($order);
        $type    = (string) ($event['event_type'] ?? '');
        $invoice = (string) ($event['invoice_id'] ?? '');
        $status  = $order->getStatusPayment();

        if ($type === 'invoice.expired') {
            if ($status !== Status::PAY_UNFINISHED || $invoice !== $this->remembered($service, 'invoice')) {
                return 'ignored';
            }
            $this->save($order->setStatusPayment(Status::PAY_CANCELED));

            return 'canceled';
        }
        if (! in_array($type, ['invoice.paid', 'invoice.overpaid', 'invoice.partial', 'invoice.partial_settled'], true)) {
            return 'ignored';
        }

        $received = isset($event['amount_received_fiat'])
            ? $event['amount_received_fiat'].' '.($event['invoice_currency'] ?? '')
            : ($event['amount_received'] ?? '?').' '.($event['currency'] ?? '');
        $paid     = $this->remembered($service, 'paid');

        if ($paid === $invoice) {
            return 'duplicate';
        }
        if ($paid !== null) {
            return $this->note($order, $service, $invoice, 'SECOND-PAYMENT', "Received $received, invoice $invoice. Refund it in the RENOVAX Payments panel if it is not due.", 'second_payment');
        }
        if (! in_array($status, [Status::PAY_UNFINISHED, Status::PAY_PENDING], true)) {
            return $this->note($order, $service, $invoice, 'REVIEW', "Received $received (invoice $invoice) for an order that was no longer waiting for payment. Refund it in the RENOVAX Payments panel if the order is not shipped.", 'review');
        }
        if (! RenovaxPaymentsClient::isPaid($event)
            || ! RenovaxPaymentsClient::covers($event, $this->getAmount($order->getPrice()), $order->getPrice()->getCurrencyId())) {
            $order->setStatusPayment(Status::PAY_PENDING);

            return $this->note($order, $service, $invoice, 'REVIEW-BEFORE-SHIPPING', "Received $received (invoice $invoice), which does not cover the order.", 'review');
        }

        // The refund goes to the invoice that has the money, which may not be the last one.
        $this->remember($service, 'invoice', $invoice);
        $this->remember($service, 'paid', $invoice);
        $this->remember($service, 'currency', (string) ($event['currency'] ?? ''));
        $order->setStatusPayment(Status::PAY_RECEIVED);

        return $this->note($order, $service, $invoice, $type === 'invoice.overpaid' ? 'OVERPAID' : 'received', $received.', transaction '.($event['tx_hash'] ?? '-'), 'paid');
    }

    /** Saves the order with a note among the data of its payment service, which the admin panel shows. */
    private function note(Order $order, OrderService $service, string $invoice, string $code, string $text, string $result): string
    {
        $service->addAttributeItems($this->attributes([$code => $text], self::ATTR.'/'.substr($invoice, 0, 8)));
        $this->save($order);

        return $result;
    }

    /** By code only: saving the order in the admin panel changes the type of its attributes. */
    private function remembered(OrderService $service, string $code): ?string
    {
        return $service->getAttributeItems()->find(fn ($item) => $item->getCode() === 'renovax-'.$code)?->getValue();
    }

    private function remember(OrderService $service, string $code, string $value): void
    {
        $item = $service->getAttributeItems()->find(fn ($item) => $item->getCode() === 'renovax-'.$code)
            ?? current($this->attributes(['renovax-'.$code => $value], self::ATTR));
        $service->setAttributeItem($item->setValue($value));
    }

    private function client(): RenovaxPaymentsClient
    {
        return new RenovaxPaymentsClient(
            $this->getConfigValue('renovax.api_base', ''), $this->getConfigValue('renovax.token', ''), 'RenovaxAimeos/1.0.0'
        );
    }

    /** Proves that an order number comes from this shop: other shops of the same merchant repeat the numbers. */
    private function key(string $id): string
    {
        return hash_hmac('sha256', 'renovax-order-'.$id, config('app.key'));
    }

    private function serviceOf(Order $order): OrderService
    {
        return $this->getBasketService($order, 'payment', $this->getServiceItem()->getCode());
    }

    private function answer(ResponseInterface $response, int $status, string $result): ResponseInterface
    {
        $response->getBody()->write($result);

        return $response->withStatus($status);
    }

    private function address(Order $order, string $type): array
    {
        $address = current($order->getAddress($type));

        return $address ? [
            'email'         => $address->getEmail(),
            'first_name'    => $address->getFirstname(),
            'last_name'     => $address->getLastname(),
            'phone'         => $address->getTelephone() ?: $address->getMobile(),
            'address_line1' => trim($address->getAddress1().' '.$address->getAddress2()),
            'address_line2' => $address->getAddress3(),
            'city'          => $address->getCity(),
            'state'         => $address->getState(),
            'postal_code'   => $address->getPostal(),
            'country'       => $address->getCountryId(),
        ] : [];
    }
}
