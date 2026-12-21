<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\BrandContext\BrandManager;
use Goldnead\BrandContext\Models\Brand;
use Goldnead\BrandContext\ServiceProvider;
use Goldnead\BrandContext\Settings\SettingsManager;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Goldnead\StatamicStorefront\Tests\TestCase;

class ShippingSettingsTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        $providers = parent::getPackageProviders($app);
        if (class_exists(ServiceProvider::class)) {
            $providers[] = ServiceProvider::class;
        }

        return $providers;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(SettingsManager::class)) {
            $this->markTestSkipped('Brand Context is optional.');
        }
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-brand-context/database/migrations');
        config(['brand-context.multi_brand' => true]);
        $brands = app(BrandManager::class);
        $brands->setCurrent($brands->default());
    }

    public function test_brand_rates_follow_zone_and_handle_after_insertion_and_removal(): void
    {
        $settings = app(SettingsManager::class);
        $methods = config('storefront.shipping.zones.de');
        $settings->for('storefront')->save(['shipping.by_handle.de.standard.amount_cent' => 650]);

        array_unshift($methods, ['handle' => 'express', 'label' => 'Express', 'amount_cent' => 850, 'free_from_cent' => null, 'pickup' => false]);
        config(['storefront.shipping.zones.de' => $methods]);
        $settings->apply(force: true);
        $rates = app(ShippingRates::class);
        $this->assertSame(['express' => 850, 'standard' => 650, 'pickup' => 0], array_column($rates->methods('DE'), 'amount_cent', 'handle'));
        $this->assertSame(990, $rates->methods('FR')[0]['amount_cent']);

        config(['storefront.shipping.zones.de' => [$methods[0], $methods[2]]]);
        $settings->apply(force: true);
        $this->assertSame(['express' => 850, 'pickup' => 0], array_column($rates->methods('DE'), 'amount_cent', 'handle'));
    }

    public function test_blank_brand_label_uses_config_and_long_brand_label_is_truncated(): void
    {
        config(['storefront.shipping.zones.de.0.label' => 'Paket']);
        $settings = app(SettingsManager::class)->for('storefront');
        $rates = app(ShippingRates::class);
        $settings->save(['shipping.by_handle.de.standard.label' => '   ']);
        $this->assertSame('Paket', $rates->methods('DE')[0]['label']);
        $settings->save(['shipping.by_handle.de.standard.label' => str_repeat('ö', 192)]);
        $this->assertSame(str_repeat('ö', 191), $rates->methods('DE')[0]['label']);
    }

    public function test_brand_overrides_follow_the_current_brand(): void
    {
        $brands = app(BrandManager::class);
        $settings = app(SettingsManager::class);
        $this->assertSame('manage storefront settings', $settings->registry()->permission('storefront'));
        $settings->for('storefront')->save([
            'shipping.by_handle.de.standard.amount_cent' => 650,
            'shipping.by_handle.de.standard.free_from_cent' => null,
            'shipping.by_handle.de.standard.label' => 'storefront::messages.shipping.fields',
        ]);
        $rates = app(ShippingRates::class);
        $method = $rates->methods('DE')[0];
        $this->assertSame(650, $method['amount_cent']);
        $this->assertNull($method['free_from_cent']);
        $this->assertSame('storefront::messages.shipping.fields', $method['label']);
        $this->assertSame(990, $rates->methods('FR')[0]['amount_cent']);
        $brands->setCurrent(Brand::create(['handle' => 'second', 'name' => 'Second']));
        $this->assertSame(490, $rates->methods('DE')[0]['amount_cent']);
    }
}
