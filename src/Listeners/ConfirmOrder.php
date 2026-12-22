<?php

namespace Goldnead\StatamicStorefront\Listeners;

use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicStorefront\Jobs\SendOrderConfirmation;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Support\Cart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ConfirmOrder
{
    public function handle(PaymentPaid $event): void
    {
        $payment = $event->payment;
        if (empty($payment->meta['storefront_cart_id'])) {
            return;
        }

        DB::transaction(function () use ($payment) {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $meta = $locked->meta;
            // Storefront snapshots physical handles at checkout, before stock can sell out.
            if ($locked->items->contains(fn ($item) => ! $item->isShipping()
                && isset($meta['storefront_cart_lines'][$item->product])
                && ! ($item->meta['digital'] ?? false))) {
                if ($this->ordersAvailable()) {
                    Order::firstOrCreate(['payment_id' => $locked->id]);
                }
            }

            if (! empty($meta['storefront_cart_lines']) && empty($meta['storefront_cart_applied'])) {
                app(Cart::class)->subtractPaid($meta['storefront_cart_id'], $meta['storefront_cart_lines'], $locked->discount_code);
                $meta['storefront_cart_applied'] = true;
                $locked->update(['meta' => $meta]);
            }
        });

        SendOrderConfirmation::dispatch($payment->id)->afterCommit();
    }

    private function ordersAvailable(): bool
    {
        $attributes = request()->attributes;
        $key = 'storefront.orders_available';
        if (! $attributes->has($key)) {
            $available = Schema::hasTable('shop_orders');
            $attributes->set($key, $available);
            if (! $available) {
                Log::warning('Missing shop_orders table. Run the Storefront order migrations.');
            }
        }

        return $attributes->get($key);
    }
}
