<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicOffers\Models\Coupon;
use Goldnead\StatamicOffers\ServiceProvider as OffersProvider;
use Goldnead\StatamicPayments\Contracts\ClosesCheckout;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Mail\OrderConfirmation;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Statamic\Addons\Manifest;
use Statamic\Facades\Antlers;

class CouponTest extends TestCase
{
    use InteractsWithCheckout { setUp as private setUpCheckout; }

    private const COUPON = '/!/storefront/cart/coupon';

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), OffersProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app->make(Manifest::class)->manifest['goldnead/statamic-offers'] = [
            'id' => 'goldnead/statamic-offers', 'slug' => 'statamic-offers', 'version' => 'dev-main',
            'namespace' => 'Goldnead\\StatamicOffers', 'autoload' => 'src/', 'provider' => OffersProvider::class,
        ];
    }

    protected function setUp(): void
    {
        $this->setUpCheckout();
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-offers/database/migrations');
    }

    private function coupon(array $values = []): Coupon
    {
        return Coupon::create($values + ['code' => 'SAVE', 'percent' => 10, 'applies_to' => Coupon::APPLIES_CART, 'active' => true]);
    }

    public function test_percent_excludes_bound_lines_and_shipping_and_confirms_discount(): void
    {
        Product::where('handle', 'shirt')->update(['price_bound' => true]);
        $coupon = $this->coupon();
        $this->postJson(self::COUPON, ['code' => 'save'])->assertOk()
            ->assertJsonPath('coupon', 'SAVE')->assertJsonPath('lines.1.price_bound', true)
            ->assertJsonPath('total_amount_cent', 4800)->assertJsonPath('discount_cent', 300)
            ->assertJsonPath('payable_cent', 4500)->assertJsonPath('coupon_invalid', false);
        $this->assertSame(0, $coupon->refresh()->used_count);
        $this->form += ['discount_cent' => 4800, 'coupon' => 'OTHER'];
        $payment = $this->order();
        $this->assertSame('SAVE', $payment->discount_code);
        $this->assertSame(5490, $payment->amount_cent);
        $this->assertSame([300, 0, 0], $payment->items->pluck('discount_cent')->all());
        $this->assertSame(1, $coupon->refresh()->used_count);
        $this->assertStringContainsString('Rabatt -3,00 EUR', (new OrderConfirmation($payment))->render());
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseCount('storefront_carts', 0);
    }

    public function test_fixed_discount_changes_free_shipping_and_tags(): void
    {
        $this->coupon(['percent' => null, 'amount_cent' => 1400, 'currency' => 'EUR']);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertOk();
        $this->assertStringContainsString('name="code"', (string) Antlers::parse('{{ shop:coupon_form }}', trusted: true));
        $this->post(self::COUPON, ['code' => 'SAVE'])->assertRedirect()->assertSessionHas('success');
        $cart = app(Cart::class);
        $rates = app(ShippingRates::class);
        $this->assertSame(0, $rates->quote($cart, 'DE', 'standard', 0)->amountCent);
        $this->assertSame(490, $rates->quote($cart, 'DE', 'standard')->amountCent);
        foreach (['cart', 'checkout'] as $tag) {
            $template = '{{ shop:'.$tag.' }}{{ coupon }} {{ total_amount }} {{ discount }} {{ payable }}{{ /shop:'.$tag.' }}';
            $this->assertSame('SAVE 63,00 EUR 14,00 EUR 49,00 EUR', trim((string) Antlers::parse($template, trusted: true)));
        }
        $html = (string) Antlers::parse('{{ shop:coupon_form }}', trusted: true);
        foreach (['SAVE', 'name="_token"', '/cart/coupon/remove'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringContainsString('Custom SAVE', (string) Antlers::parse('{{ shop:coupon_form }}Custom {{ coupon }}{{ /shop:coupon_form }}', trusted: true));
        $this->form['different_shipping'] = '0';
        $this->form['shipping_quote'] = '0';
        $this->post(self::URL, $this->form)->assertSessionHasErrors('shipping_quote');
        $this->form['shipping_quote'] = '490';
        $this->postJson(self::URL, $this->form)->assertRedirect('https://example.org/pay');
        $this->assertSame(5390, Payment::sole()->amount_cent);
    }

    /** The open checkout holds the only use. It is this buyer's, so they can order again. */
    public function test_a_single_use_coupon_survives_turning_back_at_the_provider(): void
    {
        $gateway = $this->createStubForIntersectionOfInterfaces([PaymentGateway::class, ClosesCheckout::class]);
        $gateway->method('provider')->willReturn('fake');
        $gateway->method('createPayment')->willReturn(new CheckoutSession('fake-1', 'https://example.org/1'), new CheckoutSession('fake-2', 'https://example.org/2'));
        $gateway->method('fetch')->willReturn(new RemotePayment('fake-1', Payment::STATUS_EXPIRED));
        $this->app->instance(PaymentGateway::class, $gateway);

        $coupon = $this->coupon(['max_uses' => 1]);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        $this->post(self::URL, $this->form)->assertRedirect('https://example.org/1');
        $this->assertSame(1, $coupon->refresh()->used_count);

        $this->assertSame(480, app(Cart::class)->view()['discount_cent']);
        // The same browser. Payments 1.37.1 no longer shares a checkout between two of them.
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/1');

        // The old checkout ends, gives the use back, and the new one takes it.
        $this->form['shipping']['line1'] = 'Gasse 3';
        $this->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/2');
        $this->assertSame('SAVE', Payment::latest('id')->first()->discount_code);
        $this->assertSame(1, $coupon->refresh()->used_count);

        // Nobody else gets it.
        $this->withCookie('storefront_cart', 'someone-else');
        $token = $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertOk()->getCookie('storefront_cart')->getValue();
        $this->withCookie('storefront_cart', $token);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertUnprocessable();
    }

    public function test_rejections_are_indistinguishable_and_keep_valid_code(): void
    {
        $coupon = $this->coupon();
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        foreach (['expired' => ['ends_at' => now()->subDay()], 'spent' => ['max_uses' => 1, 'used_count' => 1],
            'order' => ['applies_to' => 'order'], 'limited' => ['offers' => ['abc']]] as $code => $data) {
            $this->coupon(['code' => $code] + $data);
        }
        foreach (['missing', 'expired', 'spent', 'order', 'limited', [], ''] as $code) {
            $this->postJson(self::COUPON, ['code' => $code])->assertUnprocessable()
                ->assertJsonPath('errors.coupon', [__('storefront::messages.coupon.invalid')]);
        }
        $this->assertSame('SAVE', app(Cart::class)->view()['coupon']);
        $coupon->update(['active' => false]);
        $this->assertTrue(app(Cart::class)->view()['coupon_invalid']);
        $this->post(self::URL, $this->form)->assertSessionHasErrors(['coupon' => __('storefront::messages.coupon.expired')]);
        $this->assertSame(0, Payment::count());
        $this->postJson(self::COUPON.'/remove')->assertOk()->assertJsonPath('coupon', null)->assertJsonPath('payable_cent', 4800);
    }

    public function test_empty_and_bound_only_carts_refuse_coupon(): void
    {
        $this->coupon();
        Product::query()->update(['price_bound' => true]);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertUnprocessable()->assertJsonValidationErrors('coupon');
        app(Cart::class)->clearPaid(app(Cart::class)->currentId());
        $this->post(self::COUPON, ['code' => 'SAVE'])->assertSessionHasErrors(['coupon' => __('storefront::messages.coupon.invalid')]);
    }

    public function test_last_use_race_returns_offers_error_and_rolls_back_payment(): void
    {
        $coupon = $this->coupon(['max_uses' => 1]);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        Payment::creating(fn () => $coupon->claim());
        $this->post(self::URL, $this->form)->assertSessionHasErrors(['coupon' => __('statamic-offers::messages.coupon_cart_unavailable')]);
        $this->assertSame(0, Payment::count());
    }

    public function test_failed_payment_releases_last_use_and_login_restores_code(): void
    {
        $coupon = $this->coupon(['max_uses' => 1]);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        $payment = $this->order();
        $cart = app(Cart::class);
        $this->assertSame(1, $coupon->refresh()->used_count);
        $this->assertFalse($cart->view()['coupon_invalid']);
        PaymentFailed::dispatch($payment);
        $this->assertSame(0, $coupon->refresh()->used_count);
        $cart->login('buyer');
        request()->cookies->remove('storefront_cart');
        $cart->login('buyer');
        $this->assertSame('SAVE', $cart->view()['coupon']);
        $this->assertSame(480, $cart->view()['discount_cent']);
    }

    public function test_full_discount_is_free_with_pickup(): void
    {
        $coupon = $this->coupon(['percent' => 100]);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertJsonPath('payable_cent', 0);
        $this->form['shipping_method'] = 'pickup';
        $this->form['shipping_quote'] = '0';
        $this->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect();
        $payment = Payment::sole();
        $this->assertSame('free', $payment->provider);
        $this->assertSame(0, $payment->amount_cent);
        $this->assertSame(1, $coupon->refresh()->used_count);
        $this->assertDatabaseCount('storefront_carts', 0);
    }

    public function test_full_discount_leaves_delivery_and_clears_used_code_on_remaining_cart(): void
    {
        $this->coupon(['percent' => 100]);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        $payment = $this->order();
        $this->assertSame(990, $payment->amount_cent);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertJsonPath('discount_cent', 6300);
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseHas('storefront_carts', ['coupon_code' => null]);
        $this->assertDatabaseHas('storefront_cart_lines', ['quantity' => 1]);
    }

    public function test_coupon_attempts_are_throttled_separately_from_removal(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson(self::COUPON, ['code' => 'unknown'])->assertUnprocessable();
        }
        $this->postJson(self::COUPON, ['code' => 'unknown'])->assertTooManyRequests();
        $this->post(self::COUPON.'/remove')->assertRedirect()->assertSessionHas('success');
    }

    public function test_paid_preserves_a_replacement_coupon_on_new_items(): void
    {
        $this->coupon();
        $this->coupon(['code' => 'NEXT']);
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        $payment = $this->order();
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertOk();
        $this->postJson(self::COUPON, ['code' => 'NEXT'])->assertOk();
        PaymentPaid::dispatch($payment);
        $this->assertSame('NEXT', app(Cart::class)->view()['coupon']);
    }

    public function test_missing_column_keeps_checkout_available(): void
    {
        $this->coupon();
        $migration = require __DIR__.'/../../database/migrations/2026_12_22_000000_add_coupon_code_to_storefront_carts.php';
        $migration->down();
        try {
            $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertUnprocessable()->assertJsonValidationErrors('coupon');
            $this->postJson(self::COUPON.'/remove')->assertJsonPath('coupon', null);
            $this->assertSame(5790, $this->order()->amount_cent);
        } finally {
            $migration->up();
        }
    }

    public function test_zero_coupon_is_rejected(): void
    {
        $this->coupon(['code' => '0']);
        $this->postJson(self::COUPON, ['code' => '0'])->assertJsonValidationErrors('coupon');
        $this->assertSame(0, app(Cart::class)->view()['discount_cent']);
    }

    public function test_payable_quote_tracks_coupon_changes_and_removal(): void
    {
        $this->coupon();
        $this->postJson(self::COUPON, ['code' => 'SAVE'])->assertOk();
        $this->postJson(self::URL, ['payable_quote' => '4800'] + $this->form)->assertJsonValidationErrors('payable_quote');
        $this->postJson(self::COUPON.'/remove')->assertOk();
        $this->postJson(self::URL, ['payable_quote' => '4320'] + $this->form)->assertJsonValidationErrors('payable_quote');
        $this->assertSame(0, Payment::count());
        $this->form['payable_quote'] = '4800';
        $this->order();
    }
}
