<?php

namespace Goldnead\StatamicStorefront\Commands;

use Goldnead\StatamicStorefront\Jobs\SendStockAlert;
use Goldnead\StatamicStorefront\Models\StockAlert;
use Goldnead\StatamicStorefront\Support\Products;
use Illuminate\Console\Command;

class SendStockAlerts extends Command
{
    protected $signature = 'storefront:send-stock-alerts';

    public function getDescription(): string
    {
        return __('storefront::alerts.command');
    }

    public function handle(Products $products): int
    {
        if (! StockAlert::installed()) {
            $this->warn(__('storefront::alerts.missing'));

            return self::SUCCESS;
        }

        // A worker that died after delivery but before deletion may cause a duplicate here.
        StockAlert::where('claimed_at', '<', now()->subHour())->update(['claimed_at' => null]);

        foreach (StockAlert::whereNull('claimed_at')->lazyById() as $alert) {
            $item = $products->find($alert->handle);
            if (! $item) {
                $alert->delete();

                continue;
            }
            if (! $alert->confirmed_at || ($item['available'] !== null && $item['available'] <= 0)) {
                continue;
            }

            $claim = now()->toDateTimeString();
            if (StockAlert::whereKey($alert->getKey())->whereNull('claimed_at')
                ->where('confirmed_at', '>=', now()->subMonthsNoOverflow(12))->update(['claimed_at' => $claim])) {
                SendStockAlert::dispatch($alert->getKey(), $claim);
            }
        }

        return self::SUCCESS;
    }
}
