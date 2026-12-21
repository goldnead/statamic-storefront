<?php

namespace Goldnead\StatamicStorefront;

use Goldnead\BrandContext\Settings\SettingsRegistry;
use Goldnead\StatamicStorefront\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    public function register()
    {
        parent::register();
        $this->mergeConfigFrom(__DIR__.'/../config/storefront.php', 'storefront');
    }

    public function boot()
    {
        parent::boot();

        // Register before Brand Context applies overrides in its booted callback.
        if (class_exists(SettingsRegistry::class)) {
            Settings::registerDefaults();
            $this->app->make(SettingsRegistry::class)->register(Settings::class);
            Permission::extend(function () {
                Permission::register(Settings::settingsPermission())
                    ->label(__('storefront::messages.shipping.permission'));
            });
        }
    }

    public function bootAddon()
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('storefront:prune-carts')->daily();
    }
}
