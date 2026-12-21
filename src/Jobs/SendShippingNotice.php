<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicStorefront\Mail\ShippingNotice;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Mail\Mailable;

class SendShippingNotice extends SendOrderMail
{
    protected string $kind = 'storefront_shipping_notice';

    protected string $lock = 'storefront:shipping';

    public function handle(): void
    {
        // A queue outside the database can run this before the status commit.
        // Still paid or packed: wait for it instead of dropping the mail. If
        // the change was rolled back, the retries run out quietly.
        $status = Order::where('payment_id', $this->paymentId)->value('status');
        if (in_array($status, ['paid', 'packed'], true)) {
            $this->release(15);

            return;
        }

        parent::handle();
    }

    protected function mail(Payment $payment): ?Mailable
    {
        $order = Order::where('payment_id', $payment->id)->whereIn('status', ['shipped', 'partially_returned', 'returned'])->first();

        return $order ? new ShippingNotice($order->setRelation('payment', $payment)) : null;
    }
}
