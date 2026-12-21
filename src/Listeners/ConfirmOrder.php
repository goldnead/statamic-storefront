<?php

namespace Goldnead\StatamicStorefront\Listeners;

use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicStorefront\Jobs\SendOrderConfirmation;
use Goldnead\StatamicStorefront\Support\Cart;
use Illuminate\Support\Facades\DB;

class ConfirmOrder
{
    public function handle(PaymentPaid $event): void
    {
        $payment = $event->payment;
        if (empty($payment->meta['storefront_cart_id'])) {
            return;
        }

        DB::transaction(function () use ($payment) {
            $order = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $meta = $order->meta;
            if (! empty($meta['storefront_cart_lines']) && empty($meta['storefront_cart_applied'])) {
                app(Cart::class)->subtractPaid($meta['storefront_cart_id'], $meta['storefront_cart_lines']);
                $meta['storefront_cart_applied'] = true;
                $order->update(['meta' => $meta]);
            }
        });

        SendOrderConfirmation::dispatch($payment->id)->afterCommit();
    }
}
