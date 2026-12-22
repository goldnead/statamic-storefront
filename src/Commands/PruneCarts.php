<?php

namespace Goldnead\StatamicStorefront\Commands;

use Goldnead\StatamicStorefront\Models\StockAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneCarts extends Command
{
    protected $signature = 'storefront:prune-carts';

    public function getDescription(): string
    {
        return __('storefront::messages.prune');
    }

    public function handle(): int
    {
        DB::table('storefront_carts')->where('expires_at', '<=', now())->delete();

        if (StockAlert::installed()) {
            StockAlert::pruneExpired();
        } else {
            $this->warn(__('storefront::alerts.missing'));
        }

        return self::SUCCESS;
    }
}
