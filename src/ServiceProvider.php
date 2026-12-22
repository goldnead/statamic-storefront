<?php

namespace Goldnead\StatamicStorefront;

use Goldnead\BrandContext\Settings\SettingsRegistry;
use Goldnead\StatamicStorefront\Http\Controllers\OrderActionsController;
use Goldnead\StatamicStorefront\Http\Controllers\OrderDocumentsController;
use Goldnead\StatamicStorefront\Http\Controllers\OrdersController;
use Goldnead\StatamicStorefront\Http\Controllers\ReturnsController;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\OrderTemplate;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\ReturnTemplate;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\ShippingTemplate;
use Goldnead\StatamicStorefront\Integrations\Insights\DaysToShip;
use Goldnead\StatamicStorefront\Integrations\Insights\OpenShipments;
use Goldnead\StatamicStorefront\Integrations\Insights\ReturnRate;
use Goldnead\StatamicStorefront\Integrations\Insights\ShippingRevenue;
use Goldnead\StatamicStorefront\Integrations\WebhookManager\OrderWebhooks;
use Goldnead\StatamicStorefront\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\Permission;
use Statamic\Facades\Utility;
use Statamic\Providers\AddonServiceProvider;
use Throwable;

class ServiceProvider extends AddonServiceProvider
{
    private const INSIGHTS_METRICS = [
        OpenShipments::class => 'shop.open_shipments',
        DaysToShip::class => 'shop.days_to_ship',
        ReturnRate::class => 'shop.return_rate',
        ShippingRevenue::class => 'shop.shipping_revenue',
    ];

    protected $vite = [
        'hotFile' => __DIR__.'/../dist/hot',
        'publicDirectory' => 'dist',
        'input' => ['resources/js/cp.js'],
    ];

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
        $this->publishes([
            __DIR__.'/../resources/views/stock-alert' => resource_path('views/vendor/statamic-storefront/stock-alert'),
        ], 'storefront-stock-alert-views');
        $this->registerInsightsMetrics();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->app->booted(function () {
            app(OrderTemplate::class)->register();
            app(ReturnTemplate::class)->register();
            app(ShippingTemplate::class)->register();
            app(OrderWebhooks::class)->register();
        });

        Permission::extend(function () {
            Permission::group('statamic-storefront', __('storefront::messages.addon_name'), function () {
                Permission::register('manage storefront orders')->label(__('storefront::orders.permission'));
            });
        });

        // Use the same permission for the utility navigation and the actions.
        Gate::before(function ($user, $ability) {
            if ($ability === 'access orders utility') {
                $allowed = $user->can('manage storefront orders');
                // Statamic redirects HTML authorization exceptions to the dashboard.
                if (! $allowed && request()->routeIs('statamic.cp.utilities.orders', 'statamic.cp.utilities.orders.*')) {
                    abort(403);
                }

                return $allowed;
            }
        });

        Utility::extend(function () {
            Utility::register('orders')
                ->action([OrdersController::class, 'index'])
                ->title(__('storefront::orders.title'))
                ->navTitle(__('storefront::orders.title'))
                ->icon('package-box-crate')
                ->description(__('storefront::orders.description'))
                ->routes(function ($router) {
                    $router->middleware('can:manage storefront orders')->group(function ($router) {
                        $router->get('{order}/returns', [ReturnsController::class, 'items'])->whereNumber('order')->name('returns');
                        $router->post('{order}/returns', [ReturnsController::class, 'receive'])->whereNumber('order')->name('returns.receive');
                        $router->post('{order}/returns/confirm', [ReturnsController::class, 'confirm'])->whereNumber('order')->name('returns.confirm');
                        $router->get('{order}/delivery-note', [OrderDocumentsController::class, 'deliveryNote'])->whereNumber('order')->name('delivery-note');
                        $router->get('packing-list', [OrderDocumentsController::class, 'packingList'])->name('packing-list');
                        $router->post('packing-list/pack', [OrderDocumentsController::class, 'pack'])->name('packing-list.pack');
                        $router->post('actions', [OrderActionsController::class, 'run'])->name('actions');
                        $router->post('actions/list', [OrderActionsController::class, 'bulkActions'])->name('actions.list');
                    });
                });
        });
    }

    protected function registerInsightsMetrics(): void
    {
        $this->app->booted(function (): void {
            $facade = '\Goldnead\StatamicInsights\Facades\Insights';
            if (! class_exists($facade)) {
                return;
            }

            try {
                $manager = $facade::getFacadeRoot();
                if (! is_object($manager) || ! method_exists($manager, 'registerMetric')) {
                    return;
                }

                foreach (self::INSIGHTS_METRICS as $class => $handle) {
                    $manager->registerMetric($class, $handle);
                }
            } catch (Throwable $e) {
                Log::warning('statamic-storefront: could not register Insights metrics.', [
                    'exception' => $e->getMessage(),
                ]);
            }
        });
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('storefront:send-stock-alerts')->everyTenMinutes()->withoutOverlapping();
        $schedule->command('storefront:prune-carts')->daily();
    }
}
