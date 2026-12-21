<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentCommunication;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\CheckoutGuard;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\PaymentLog;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\OrderTemplate;
use Goldnead\StatamicStorefront\Jobs\SendOrderConfirmation;
use Goldnead\StatamicStorefront\Mail\OrderConfirmation;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Statamic\Facades\Antlers;

class CheckoutTest extends TestCase
{
    private const URL = '/!/storefront/checkout';

    private string $token;

    private array $form = [
        'email' => 'buyer@example.org',
        'billing' => ['name' => 'Eva Muster', 'company' => 'Studio', 'line1' => 'Ring 1', 'postal_code' => '10115', 'city' => 'Berlin', 'country' => 'DE'],
        'different_shipping' => '1',
        'shipping' => ['name' => 'Leo Muster', 'line1' => 'Gasse 2', 'line2' => 'Haus B', 'postal_code' => '1010', 'city' => 'Wien', 'country' => 'AT'],
        'shipping_method' => 'standard',
        'shipping_quote' => '990',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['statamic-payments.webhook_url' => false]);
        app()->setLocale('de');
        foreach (['statamic-products', 'statamic-payments'] as $package) {
            $this->loadMigrationsFrom(__DIR__."/../../vendor/goldnead/$package/database/migrations");
        }
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $gateway = $this->createStub(PaymentGateway::class);
        $gateway->method('provider')->willReturn('fake');
        $gateway->method('createPayment')->willReturn(new CheckoutSession('fake-1', 'https://example.org/pay'));
        $this->app->instance(PaymentGateway::class, $gateway);

        Product::create(['handle' => 'cd', 'type' => 'physical', 'amount_cent' => 1500, 'name' => 'Music']);
        $shirt = Product::create(['handle' => 'shirt', 'type' => 'physical', 'amount_cent' => 1800, 'name' => 'Shirt']);
        $shirt->variants()->create(['sku' => 'shirt-m', 'options' => ['size' => 'm'], 'stock' => 5]);

        $this->withCredentials();
        $this->token = $this->postJson('/!/storefront/cart/add', ['handle' => 'cd', 'quantity' => 2])
            ->assertOk()->getCookie('storefront_cart')->getValue();
        $this->withCookie('storefront_cart', $this->token);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'shirt-m'])->assertOk();
    }

    protected function tearDown(): void
    {
        Catalogue::forgetResolvers();
        parent::tearDown();
    }

    private function order(): Payment
    {
        $this->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/pay');

        return Payment::sole();
    }

    public function test_standard_checkout_uses_variant_quantities_and_delivery_country(): void
    {
        $payment = $this->order();
        $this->assertSame('buyer@example.org', $payment->email);
        $this->assertSame('Eva Muster', $payment->name);
        $this->assertSame('DE', $payment->country);
        $this->assertSame("Ring 1\n10115 Berlin", $payment->meta['address']);
        $this->assertSame('Studio', $payment->meta['company']);
        $this->assertEquals($this->form['shipping'], $payment->meta['shipping_address']);
        $this->assertArrayNotHasKey('storefront_cart_token', $payment->meta);
        $this->assertEquals(['cd' => 2, 'shirt-m' => 1], $payment->meta['storefront_cart_lines']);
        $this->assertCount(3, $payment->items);
        $this->assertSame(2, $payment->items->firstWhere('product', 'cd')->quantity);
        $this->assertSame(1, $payment->items->firstWhere('product', 'shirt-m')->quantity);
        $shipping = $payment->items->firstWhere('kind', 'shipping');
        $this->assertSame('standard', $shipping->meta['method']);
        $this->assertSame(990, $shipping->amount_cent);
        $this->assertSame(5790, $payment->amount_cent);
        $this->assertNull($payment->consent_at);
        $this->assertNull($payment->consent_text);
        $this->assertDatabaseCount('storefront_cart_lines', 2);
        Mail::assertNothingSent();
    }

    public function test_paid_clears_cart_and_confirms_once(): void
    {
        $payment = $this->order();
        request()->cookies->remove('storefront_cart');
        PaymentPaid::dispatch($payment);
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseCount('storefront_cart_lines', 0);
        Mail::assertSent(OrderConfirmation::class, 1);
        Mail::assertSent(OrderConfirmation::class, function ($mail) {
            $html = $mail->render();
            foreach (['2 × Music', 'Shirt', 'Standardversand 9,90 EUR', 'Gasse 2', 'Haus B', '1010 Wien', '57,90 EUR'] as $text) {
                $this->assertStringContainsString($text, $html);
            }

            return $mail->hasTo('buyer@example.org');
        });
        $this->assertSame('sent', PaymentCommunication::where('payment_id', $payment->id)->where('kind', 'storefront_order_confirmation')->sole()->status);
    }

    public function test_pickup_needs_no_delivery_address(): void
    {
        $this->form['shipping_method'] = 'pickup';
        $this->form['shipping_quote'] = '0';
        unset($this->form['shipping']);
        $payment = $this->order();
        $this->assertArrayNotHasKey('shipping_address', $payment->meta);
        PaymentPaid::dispatch($payment);
        Mail::assertSent(OrderConfirmation::class, fn ($mail) => str_contains($mail->render(), 'Abholung'));
    }

    public function test_physical_cart_ignores_consent_and_defaults_to_billing(): void
    {
        $this->form['different_shipping'] = '0';
        $this->form['shipping_quote'] = '490';
        $this->form['consent'] = '1';
        $payment = $this->order();
        $this->assertEquals($this->form['billing'], $payment->meta['shipping_address']);
        $this->assertNull($payment->consent_at);
        $this->assertNull($payment->consent_text);
    }

    public function test_unrelated_payment_is_ignored(): void
    {
        $payment = $this->order();
        $payment->meta = [];
        PaymentPaid::dispatch($payment);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('storefront_cart_lines', 2);
    }

    public function test_locked_cart_rejects_second_click(): void
    {
        $this->order();
        Cache::lock('storefront:checkout:'.app(Cart::class)->currentId(), 30)->get(function () {
            $this->post(self::URL, $this->form)->assertSessionHasErrors(['checkout' => __('storefront::messages.checkout.busy')]);
        });
        $this->assertSame(1, Payment::count());
    }

    public function test_unsupported_country_returns_to_form_with_old_values(): void
    {
        $this->form['shipping']['country'] = 'CH';
        $this->from('/shop')->post(self::URL, $this->form)->assertRedirect('/shop')
            ->assertSessionHasErrors(['country' => 'Wir liefern leider nicht nach CH.']);
        $html = (string) Antlers::parse('{{ shop:checkout }}{{ old:email }} {{ errors }}{{ message }}{{ /errors }}{{ /shop:checkout }}', trusted: true);
        $this->assertStringContainsString('buyer@example.org Wir liefern leider nicht nach CH.', $html);
        $this->assertSame(0, Payment::count());
    }

    public function test_checkout_tag_exposes_action_rates_lines_and_localized_button(): void
    {
        foreach (['de' => 'Zahlungspflichtig bestellen', 'en' => 'Place order and pay'] as $locale => $button) {
            app()->setLocale($locale);
            $html = (string) Antlers::parse('{{ shop:checkout country="AT" }}{{ action }} {{ lines }}{{ handle }} {{ /lines }}{{ shipping_methods }}{{ handle }} {{ amount_cent }}{{ /shipping_methods }} {{ if requires_consent }}consent{{ /if }}{{ submit }}{{ /shop:checkout }}', trusted: true);
            $this->assertStringContainsString(self::URL.' cd shirt-m standard 990 '.$button, $html);
        }
    }

    public function test_invalid_fields_and_method_never_start_payment(): void
    {
        $this->postJson(self::URL, ['shipping_quote' => null] + $this->form)->assertJsonValidationErrors('shipping_quote');
        $this->postJson(self::URL, ['email' => 'bad', 'different_shipping' => 'x'] + $this->form)
            ->assertJsonValidationErrors(['email', 'different_shipping']);
        $this->postJson(self::URL, ['shipping' => ['line1' => "bad\nline"]] + $this->form)
            ->assertJsonValidationErrors(['shipping.line1', 'shipping.country']);
        $this->postJson(self::URL, ['shipping_method' => 'unknown'] + $this->form)->assertJsonValidationErrors('method');
        $this->assertSame(0, Payment::count());
    }

    public function test_payments_refusal_returns_to_form_and_keeps_cart(): void
    {
        config(['statamic-payments.protection.blocklist.emails' => [$this->form['email']]]);
        $this->from('/shop')->post(self::URL, $this->form)->assertRedirect('/shop')
            ->assertSessionHasErrors(['checkout' => CheckoutGuard::message('blocked_email')]);
        $this->assertSame(0, Payment::count());
        $this->assertDatabaseCount('storefront_cart_lines', 2);
    }

    public function test_unavailable_line_blocks_partial_checkout(): void
    {
        Product::where('handle', 'cd')->update(['active' => false]);
        $this->post(self::URL, $this->form)->assertSessionHasErrors(['checkout']);
        $this->assertSame(0, Payment::count());
    }

    public function test_optional_template_registration_and_rendered_content(): void
    {
        $registry = new class
        {
            public array $definition;

            public function register(array $definition): void
            {
                $this->definition = $definition;
            }
        };
        $this->app->instance('email-templates.registry', $registry);
        app(OrderTemplate::class)->register();
        $this->assertSame('storefront_order_confirmation', $registry->definition['slug']);
        $this->assertSame(PaymentPaid::class, $registry->definition['event']);
        $this->assertStringContainsString('{{ address }}', $registry->definition['defaults']()['body']);

        $template = $this->createMock(OrderTemplate::class);
        $template->expects($this->once())->method('render')->willReturnCallback(function ($data) {
            $this->assertStringContainsString('Gasse 2', $data['address']);
            $this->assertStringContainsString('Standardversand', $data['items']);

            return ['subject' => 'Danke', 'html' => '<p>'.$data['total'].'</p>'];
        });
        $this->app->instance(OrderTemplate::class, $template);
        PaymentPaid::dispatch($this->order());
        Mail::assertSent(OrderConfirmation::class, fn ($mail) => $mail->subject === 'Danke' && $mail->render() === '<p>57,90 EUR</p>');
    }

    public function test_readme_checkout_form_renders_without_consent_for_physical_cart(): void
    {
        $readme = file_get_contents(__DIR__.'/../../README.md');
        preg_match('/{{ shop:checkout country="DE" }}.*?{{ \/shop:checkout }}/s', $readme, $matches);
        $html = (string) Antlers::parse($matches[0], ['csrf_field' => csrf_field()], trusted: true);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('name="billing[line1]"', $html);
        $this->assertStringContainsString('name="shipping_quote"', $html);
        $this->assertStringContainsString('data-cent="490"', $html);
        $this->assertStringContainsString('data-cent="0"', $html);
        $this->assertStringContainsString('value="pickup"', $html);
        $this->assertStringContainsString('Zahlungspflichtig bestellen', $html);
        $this->assertStringNotContainsString('name="consent"', $html);
    }

    public function test_existing_log_entry_prevents_resending_after_cart_token_rotation(): void
    {
        $payment = $this->order();
        app(PaymentLog::class)->mail($payment, 'storefront_order_confirmation', $payment->email);
        app(Cart::class)->login('buyer');
        $this->assertDatabaseMissing('storefront_carts', ['token_hash' => hash('sha256', $this->token)]);
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseCount('storefront_cart_lines', 0);
        Mail::assertNothingSent();
    }

    public function test_paid_only_subtracts_ordered_quantities_once(): void
    {
        $payment = $this->order();
        Product::create(['handle' => 'book', 'type' => 'physical', 'amount_cent' => 500, 'name' => 'Book']);
        foreach (['book', 'cd'] as $handle) {
            $this->postJson('/!/storefront/cart/add', compact('handle'))->assertOk();
        }
        PaymentPaid::dispatch($payment);
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseCount('storefront_cart_lines', 2);
        foreach (['book', 'cd'] as $handle) {
            $this->assertDatabaseHas('storefront_cart_lines', ['handle' => $handle, 'quantity' => 1]);
        }
    }

    private function confirmationJob(): SendOrderConfirmation
    {
        Queue::fake();
        $payment = $this->order();
        PaymentPaid::dispatch($payment);
        Queue::assertPushed(SendOrderConfirmation::class, fn ($job) => $job->paymentId === $payment->id);

        return Queue::pushed(SendOrderConfirmation::class)->sole();
    }

    public function test_failed_send_retries_and_only_sends_once(): void
    {
        $job = $this->confirmationJob();
        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 60, 300, 900], $job->backoff);
        $fake = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new RuntimeException('offline'));
        try {
            $job->handle();
            $this->fail('Expected queue retry');
        } catch (RuntimeException $exception) {
            $this->assertSame('offline', $exception->getMessage());
        }
        $this->assertSame(0, PaymentCommunication::count());
        Mail::swap($fake);
        $job->handle();
        $job->handle();
        Mail::assertSent(OrderConfirmation::class, 1);
        $this->assertSame('sent', PaymentCommunication::sole()->status);
    }

    public function test_exhausted_job_logs_failure(): void
    {
        $job = $this->confirmationJob();
        $job->failed(new RuntimeException('offline'));
        $this->assertSame('failed', PaymentCommunication::sole()->status);
        $job->handle();
        Mail::assertSent(OrderConfirmation::class, 1);
    }

    public function test_missing_sent_log_does_not_fail_job_after_sending(): void
    {
        $job = $this->confirmationJob();
        $log = $this->createMock(PaymentLog::class);
        $log->expects($this->once())->method('mail')->willReturn(null);
        $this->app->instance(PaymentLog::class, $log);

        $job->handle();

        Mail::assertSent(OrderConfirmation::class, 1);
    }

    public function test_login_reuses_open_payment(): void
    {
        $payment = $this->order();
        app(Cart::class)->login('buyer');
        $token = request()->cookie('storefront_cart');
        $this->assertNotSame($this->token, $token);
        $this->withCookie('storefront_cart', $token);
        $this->assertSame($payment->id, $this->order()->id);
        $this->assertSame(Payment::STATUS_OPEN, $payment->fresh()->status);
    }

    public function test_gateway_exception_returns_form_error(): void
    {
        Exceptions::fake();
        $failure = new RuntimeException('offline');
        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->method('provider')->willReturn('fake');
        $gateway->expects($this->once())->method('createPayment')->willThrowException($failure);
        $this->app->instance(PaymentGateway::class, $gateway);
        $this->from('/shop')->post(self::URL, $this->form)->assertRedirect('/shop')
            ->assertSessionHasErrors(['checkout' => 'Die Zahlung konnte gerade nicht gestartet werden. Bitte versuche es gleich noch einmal.']);
        Exceptions::assertReported(fn (RuntimeException $exception) => $exception === $failure);
    }

    public function test_changed_shipping_requires_review_and_shows_new_rates(): void
    {
        $template = '{{ shop:checkout country="DE" }}{{ shipping_methods }}{{ handle }} {{ amount_cent }} {{ /shipping_methods }}{{ /shop:checkout }}';
        $this->assertStringContainsString('standard 490', (string) Antlers::parse($template, trusted: true));
        $this->form['shipping_quote'] = '490';
        $this->from('/shop')->post(self::URL, $this->form)->assertRedirect('/shop')
            ->assertSessionHasErrors(['shipping_quote' => 'Die Versandkosten für dieses Land sind 9,90 EUR. Bitte prüfe deine Bestellung.']);
        $this->assertSame(0, Payment::count());
        $this->assertSame('standard 990', trim((string) Antlers::parse($template, trusted: true)));
    }

    public function test_checkout_requires_csrf_token(): void
    {
        // Laravel skips CSRF verification in the testing environment.
        $this->app['env'] = 'local';
        $this->post(self::URL, $this->form)->assertStatus(419);
        $this->assertSame(0, Payment::count());
        $this->withSession(['_token' => $token = csrf_token()]);
        $this->post(self::URL, ['_token' => $token] + $this->form)->assertRedirect('https://example.org/pay');
    }
}
