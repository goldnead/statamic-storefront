<?php

namespace Goldnead\StatamicStorefront\Listeners;

use Goldnead\StatamicPayments\Events\WithdrawalConfirmed;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AnnounceReturn
{
    public function handle(WithdrawalConfirmed $event): void
    {
        if (! $event->payment) {
            return;
        }

        // Payments rolls back its pending flag when a synchronous listener fails.
        if (! Schema::hasTable('shop_orders') || ! ShopReturn::available()) {
            throw new RuntimeException(__('storefront::returns.setup'));
        }

        DB::transaction(function () use ($event) {
            $order = Order::where('payment_id', $event->payment->id)->lockForUpdate()->first();
            if ($order?->allows('returned')) {
                ShopReturn::firstOrCreate(['withdrawal_id' => $event->withdrawal->id], [
                    'order_id' => $order->id, 'status' => 'announced',
                ]);
            }
        });
    }
}
