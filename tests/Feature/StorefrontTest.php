<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicInsights\Facades\Insights;
use Goldnead\StatamicStorefront\Integrations\Insights\OpenShipments;
use Goldnead\StatamicStorefront\ServiceProvider;
use Goldnead\StatamicStorefront\Tests\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class StorefrontTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_provider_boots_without_insights(): void
    {
        if (class_exists(Insights::class)) {
            $this->markTestSkipped('Booting without Insights requires the optional package to be absent.');
        }

        $this->assertTrue($this->app->isBooted());
        $this->assertInstanceOf(ServiceProvider::class, $this->app->getProvider(ServiceProvider::class));
        $this->assertFalse(class_exists(OpenShipments::class, false));
    }

    public function test_provider_loads_and_merges_storefront_config(): void
    {
        $this->assertInstanceOf(ServiceProvider::class, $this->app->getProvider(ServiceProvider::class));
        $this->assertSame(30, config('storefront.cart_lifetime_days'));
    }

    public function test_addon_name_is_available_in_both_languages(): void
    {
        foreach (['en', 'de'] as $locale) {
            $this->assertTrue(app('translator')->hasForLocale('storefront::messages.addon_name', $locale));
            $this->assertSame('Statamic Storefront', __('storefront::messages.addon_name', [], $locale));
        }
    }
}
