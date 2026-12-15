<?php

namespace Renovax\Bagisto;

use RenovaxPaymentsClient;
use Webkul\Payment\Payment\Payment;
use Webkul\Sales\Contracts\Order;
use Webkul\Sales\Repositories\OrderCommentRepository;

class Renovax extends Payment
{
    protected $code = 'renovax';

    public function isAvailable()
    {
        return parent::isAvailable() && $this->getConfigData('token') && $this->getConfigData('webhook_secret');
    }

    public function getRedirectUrl()
    {
        return route('renovax.redirect');
    }

    public function getImage()
    {
        return 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/icon.png'));
    }

    public function client(): RenovaxPaymentsClient
    {
        return new RenovaxPaymentsClient($this->getConfigData('api_base'), $this->getConfigData('token'), 'RenovaxBagisto/1.0.0');
    }

    /** Proves that an order number comes from this shop: other shops of the same merchant repeat the numbers. */
    public static function key($orderId): string
    {
        return hash_hmac('sha256', 'renovax-order-'.$orderId, config('app.key'));
    }

    /** Adds a note once, even if the event is repeated. */
    public static function note(Order $order, string $text): void
    {
        $comments = app(OrderCommentRepository::class);
        $note     = ['order_id' => $order->id, 'comment' => $text];
        if (! $comments->findOneWhere($note)) {
            $comments->create($note + ['customer_notified' => 0]);
        }
    }
}
