<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicProducts\Models\Product;
use Illuminate\Mail\PendingMail;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;

trait InteractsWithCheckout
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
        // Laravel's PendingMailFake returns null even for successful deliveries.
        $mailer = new class(Mail::getFacadeRoot()) extends MailFake
        {
            public SentMessage $result;

            public function to($users)
            {
                return (new PendingMail($this))->to($users);
            }

            public function send($view, array $data = [], $callback = null)
            {
                parent::send($view, $data, $callback);

                return $this->result;
            }
        };
        $mailer->result = $this->createStub(SentMessage::class);
        Mail::swap($mailer);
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
}
