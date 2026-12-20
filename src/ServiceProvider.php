<?php

namespace Goldnead\StatamicStorefront;

use Illuminate\Console\Scheduling\Schedule;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    public function bootAddon()
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('storefront:prune-carts')->daily();
    }
}
