<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicStorefront\Mail\OrderConfirmation;
use Illuminate\Mail\Mailable;

class SendOrderConfirmation extends SendOrderMail
{
    protected string $kind = 'storefront_order_confirmation';

    protected string $lock = 'storefront:confirmation';

    protected function mail(Payment $payment): ?Mailable
    {
        return new OrderConfirmation($payment);
    }
}
