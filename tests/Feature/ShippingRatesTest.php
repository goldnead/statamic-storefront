<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Antlers;

class ShippingRatesTest extends TestCase
{
    private Cart $cart;

    private ShippingRates $rates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-products/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->cart = app(Cart::class);
        $this->rates = app(ShippingRates::class);
        app()->setLocale('de');
    }

    protected function tearDown(): void
    {
        Catalogue::forgetResolvers();
        parent::tearDown();
    }

    private function addProduct(int $cent): Product
    {
        $product = Product::create(['handle' => 'cd', 'type' => 'physical', 'amount_cent' => $cent, 'name' => 'Music', 'stock' => 5]);
        $this->cart->change('cd', 1, true);

        return $product;
    }

    public static function totals(): array
    {
        return [
            'below' => [4999, 0, 490],
            'exact' => [5000, 0, 0],
            'discount' => [5500, 1000, 490],
            'exact after discount' => [5500, 500, 0],
        ];
    }

    #[DataProvider('totals')]
    public function test_free_shipping_after_discount(int $price, int $discount, int $expected): void
    {
        $this->addProduct($price);
        $this->assertEquals(new Shipping('standard', 'Standardversand', $expected), $this->rates->quote($this->cart, 'de', 'standard', $discount));
    }

    public function test_quote_limits_multibyte_labels_and_falls_back_for_blank_labels(): void
    {
        $this->addProduct(500);
        $label = str_repeat('Ä', 191);
        config(['storefront.shipping.zones.de.0.label' => $label.'ö']);
        $this->assertSame($label, $this->rates->quote($this->cart, 'DE', 'standard')->label);
        config(['storefront.shipping.zones.de.0.label' => '   ']);
        $this->assertSame('Standardversand', $this->rates->quote($this->cart, 'DE', 'standard')->label);
    }

    public function test_configured_translation_keys_are_literal_quote_labels(): void
    {
        $this->addProduct(500);
        foreach (['storefront::messages.shipping.fields', 'storefront::messages.shipping.standard'] as $label) {
            config(['storefront.shipping.zones.de.0.label' => $label]);
            $this->assertSame($label, $this->rates->quote($this->cart, 'DE', 'standard')->label);
        }
    }

    public function test_pickup_needs_no_address(): void
    {
        $this->addProduct(500);
        $this->assertEquals(new Shipping('pickup', 'Abholung', 0, false), $this->rates->quote($this->cart, 'DE', 'pickup'));
    }

    public function test_eu_zone_has_no_pickup_or_default_threshold(): void
    {
        $this->addProduct(9000);
        foreach (explode(' ', 'AT BE BG CY CZ DK EE ES FI FR GR HR HU IE IT LT LU LV MT NL PL PT RO SE SI SK') as $country) {
            $this->assertSame(['standard'], array_column($this->rates->methods($country), 'handle'));
            $this->assertSame(990, $this->rates->quote($this->cart, $country, 'standard')->amountCent);
        }
        $this->expectException(ValidationException::class);
        $this->rates->quote($this->cart, 'AT', 'pickup');
    }

    public function test_configured_methods_replace_defaults_and_unknown_handles_are_rejected(): void
    {
        $this->addProduct(1200);
        config(['storefront.shipping.zones.de' => [
            ['handle' => 'express', 'label' => 'Express', 'amount_cent' => 850, 'free_from_cent' => null, 'pickup' => false],
        ]]);
        $this->assertNull($this->rates->methods('DE')[0]['amount']);
        $this->assertEquals(new Shipping('express', 'Express', 850), $this->rates->quote($this->cart, 'DE', 'express'));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Diese Versandart ist nicht verfügbar.');
        $this->rates->quote($this->cart, 'DE', 'standard');
    }

    public function test_switzerland_is_rejected_with_a_sentence(): void
    {
        $this->addProduct(5000);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Wir liefern leider nicht nach CH.');
        $this->rates->quote($this->cart, 'CH', 'standard');
    }

    public function test_empty_and_download_only_carts_skip_shipping_validation(): void
    {
        $this->assertNull($this->rates->quote($this->cart, 'CH', 'unknown'));
        $this->addProduct(500)->update(['type' => Product::TYPE_DOWNLOAD]);
        $this->assertSame(['cd'], $this->cart->view()['unavailable']);
        $this->assertNull($this->rates->quote($this->cart, 'CH', 'unknown'));
        $this->assertSame('', (string) Antlers::parse('{{ shop:shipping_methods country="CH" }}{{ handle }}{{ /shop:shipping_methods }}', trusted: true));
    }

    public function test_shipping_methods_tag_shows_live_prices(): void
    {
        $this->addProduct(2500);
        $tag = '{{ shop:shipping_methods country="DE" }}{{ handle }} {{ label }} {{ amount }}{{ if free }}!{{ /if }}{{ if pickup }}*{{ /if }}|{{ /shop:shipping_methods }}';
        $this->assertSame('standard Standardversand 4,90 EUR|pickup Abholung 0,00 EUR!*|', (string) Antlers::parse($tag, trusted: true));
        $this->cart->change('cd', 2, false);
        $this->assertSame('standard Standardversand 0,00 EUR!|pickup Abholung 0,00 EUR!*|', (string) Antlers::parse($tag, trusted: true));
    }
}
