<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicStorefront\ServiceProvider;
use Goldnead\StatamicStorefront\Tests\TestCase;

class StorefrontTest extends TestCase
{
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
