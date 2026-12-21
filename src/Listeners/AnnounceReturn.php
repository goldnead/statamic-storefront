<?php

namespace Goldnead\StatamicStorefront\Listeners;

use Goldnead\StatamicPayments\Events\WithdrawalConfirmed;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AnnounceReturn
{
    public function handle(WithdrawalConfirmed $event): void
    {
        if (! $event->payment || ! Schema::hasTable('shop_orders') || ! ShopReturn::available()) {
            return;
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
