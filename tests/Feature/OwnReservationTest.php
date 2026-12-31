<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\ClosesCheckout;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\CheckoutGuard;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Statamic\Facades\Antlers;

/** The buyer turned back at the provider, and their own open checkout holds the last unit. */
class OwnReservationTest extends TestCase
{
    use InteractsWithCheckout;

    /** @var PaymentGateway&ClosesCheckout&object{status: array<string, string>, closable: bool, down: bool, silent: bool} */
    private object $provider;

    private bool $deliveryFails = false;

    private function lastUnit(int $stock = 1): Payment
    {
        $this->provider = new class implements ClosesCheckout, PaymentGateway
        {
            /** @var array<string, string> */
            public array $status = [];

            public bool $closable = true;

            public bool $down = false;

            public bool $silent = false;

            public function createPayment(array $payload): CheckoutSession
            {
                if ($this->silent) {
                    throw new ProviderUnavailable('timeout');
                }
                $id = 'fake-'.(count($this->status) + 1);
                $this->status[$id] = Payment::STATUS_OPEN;

                return new CheckoutSession($id, "https://example.org/$id");
            }

            public function fetch(string $providerId): RemotePayment
            {
                return new RemotePayment($providerId, $this->status[$providerId]);
            }

            public function provider(): string
            {
                return 'fake';
            }

            public function closeCheckout(string $providerId): void
            {
                if ($this->down) {
                    throw new ProviderUnavailable('offline');
                }
                if ($this->closable && $this->status[$providerId] === Payment::STATUS_OPEN) {
                    $this->status[$providerId] = Payment::STATUS_EXPIRED;
                }
            }
        };
        $this->app->instance(PaymentGateway::class, $this->provider);
        ProductVariant::where('sku', 'shirt-m')->update(['stock' => $stock]);

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-1');

        return Payment::sole();
    }

    private function stock(): array
    {
        return array_values(ProductVariant::where('sku', 'shirt-m')->first(['stock', 'stock_held'])->only(['stock', 'stock_held']));
    }

    /** Past the minutes in which Payments answers the same order with the same checkout. */
    private function later(): void
    {
        $this->travel(Checkout::REUSE_MINUTES + 1)->minutes();
    }

    public function test_the_buyer_can_pay_after_turning_back_with_the_last_unit(): void
    {
        $first = $this->lastUnit();
        $this->assertSame([1, 1], $this->stock());
        $this->later();

        $html = (string) Antlers::parse('{{ shop:checkout }}{{ lines }}[{{ handle }}:{{ available }}]{{ /lines }}|{{ unavailable }}{{ value }}{{ /unavailable }}{{ /shop:checkout }}', trusted: true);
        $this->assertStringContainsString('[shirt-m:1]', $html);
        $this->assertStringEndsWith('|', $html);

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
        $this->assertSame(Payment::STATUS_EXPIRED, $first->fresh()->status);
        $this->assertSame([1, 1], $this->stock());

        $this->provider->status['fake-2'] = Payment::STATUS_PAID;
        app(Fulfilment::class)->handle('fake-2');
        $this->assertSame([0, 0], $this->stock());
        $this->assertSame(0, DB::table('product_stock_holds')->where('status', 'held')->count());
        $this->assertDatabaseCount('storefront_cart_lines', 0);
    }

    public function test_the_same_order_at_once_leads_back_to_the_open_checkout(): void
    {
        $this->lastUnit();
        // The same browser. Payments 1.37.1 no longer shares a checkout between two of them.
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-1');
        $this->assertSame(1, Payment::count());
    }

    public function test_a_corrected_address_closes_the_old_checkout(): void
    {
        $first = $this->lastUnit();
        $this->form['shipping']['line1'] = 'Gasse 3';
        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
        $this->assertSame(Payment::STATUS_EXPIRED, $first->fresh()->status);
        $this->assertSame([1, 1], $this->stock());
    }

    public function test_the_reserved_quantity_can_be_set_again_but_not_raised(): void
    {
        $this->lastUnit(2);
        $this->postJson('/!/storefront/cart/update', ['handle' => 'shirt-m', 'quantity' => 2])->assertOk();
        $this->postJson('/!/storefront/cart/update', ['handle' => 'shirt-m', 'quantity' => 3])->assertJsonValidationErrors('quantity');
        $this->postJson('/!/storefront/cart/update', ['handle' => 'shirt-m', 'quantity' => 1])->assertOk();
    }

    public function test_another_buyer_does_not_get_the_reserved_unit(): void
    {
        $first = $this->lastUnit();
        $this->withCookie('storefront_cart', 'someone-else');
        $this->postJson('/!/storefront/cart/add', ['handle' => 'shirt-m'])->assertJsonValidationErrors('quantity');

        // Put in the cart while it was still free, then ordered too late.
        $token = $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertOk()->getCookie('storefront_cart')->getValue();
        $this->withCookie('storefront_cart', $token);
        $cart = DB::table('storefront_carts')->where('token_hash', hash('sha256', $token))->value('id');
        DB::table('storefront_cart_lines')->insert(['cart_id' => $cart, 'handle' => 'shirt-m', 'quantity' => 1]);

        $this->post(self::URL, ['email' => 'other@example.org'] + $this->form)->assertSessionHasErrors('checkout');
        $this->assertSame(1, Payment::count());
        $this->assertSame(Payment::STATUS_OPEN, $first->fresh()->status);
        $this->assertSame([1, 1], $this->stock());
    }

    public function test_a_checkout_paid_meanwhile_is_fulfilled_instead_of_paid_twice(): void
    {
        $first = $this->lastUnit();
        $this->later();
        $this->provider->status['fake-1'] = Payment::STATUS_PAID;

        $this->from('/kasse')->post(self::URL, $this->form)->assertRedirect('/kasse')
            ->assertSessionHasErrors(['checkout' => CheckoutGuard::message('already_paid')]);
        $this->assertSame(1, Payment::count());
        $this->assertTrue($first->fresh()->isPaid());
        $this->assertSame([0, 0], $this->stock());
        $this->assertDatabaseCount('storefront_cart_lines', 0);
    }

    /** Paid, but a listener failed: the payment is `paid` without `fulfilled_at`, and the cart still holds the goods. */
    private function paidButNotDelivered(int $stock = 5): Payment
    {
        $first = $this->lastUnit($stock);
        $this->later();
        $this->provider->status['fake-1'] = Payment::STATUS_PAID;
        $this->deliveryFails = true;
        Order::creating(fn () => $this->deliveryFails ? throw new RuntimeException('listener broke') : null);

        $this->orderAgain('unavailable');
        $this->assertTrue($first->fresh()->isPaid());
        $this->assertNull($first->fresh()->fulfilled_at);
        $this->assertDatabaseCount('storefront_cart_lines', 2);

        return $first;
    }

    private function orderAgain(string $refusal): void
    {
        $message = $refusal === 'unavailable' ? __('storefront::messages.checkout.unavailable') : CheckoutGuard::message($refusal);
        $this->from('/kasse')->post(self::URL, $this->form)->assertRedirect('/kasse')->assertSessionHasErrors(['checkout' => $message]);
    }

    /** With the last unit, the cart no longer shows what was paid. */
    #[TestWith([5])]
    #[TestWith([1])]
    public function test_a_paid_order_that_was_not_delivered_is_delivered_instead_of_paid_twice(int $stock): void
    {
        $first = $this->paidButNotDelivered($stock);

        // Still broken: no second payment either.
        $this->orderAgain('unavailable');
        $this->assertSame(1, Payment::count());

        $this->deliveryFails = false;
        $this->orderAgain('already_paid');
        $this->assertSame(1, Payment::count());
        $this->assertNotNull($first->fresh()->fulfilled_at);
        $this->assertSame(1, Order::count());
        $this->assertSame([$stock - 1, 0], $this->stock());
        $this->assertDatabaseCount('storefront_cart_lines', 0);
    }

    /** The provider confirmed the money before. A different answer now must not reopen the checkout. */
    public function test_an_unclear_answer_does_not_turn_a_paid_order_into_an_unpaid_one(): void
    {
        $first = $this->paidButNotDelivered();
        $this->deliveryFails = false;
        $this->provider->status['fake-1'] = Payment::STATUS_EXPIRED;

        $this->orderAgain('unavailable');
        $this->assertTrue($first->fresh()->isPaid());
        $this->assertSame(1, Payment::count());

        $this->provider->status['fake-1'] = Payment::STATUS_PAID;
        $this->orderAgain('already_paid');
        $this->assertNotNull($first->fresh()->fulfilled_at);
        $this->assertSame(1, Payment::count());
    }

    /** The money went back, so the same goods can be bought again. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_an_undelivered_order_whose_money_went_back_does_not_block_the_cart(bool $refunded): void
    {
        $first = $this->paidButNotDelivered();
        $this->deliveryFails = false;
        $first->fresh()->forceFill($refunded ? ['refunded_cent' => $first->amount_cent] : ['charged_back_at' => now()])->save();

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
        $this->assertNull($first->fresh()->fulfilled_at);
    }

    /** Delivery keeps failing, and the buyer took the paid goods out to order something else. */
    public function test_an_undelivered_order_does_not_block_other_goods(): void
    {
        $first = $this->paidButNotDelivered();
        $this->postJson('/!/storefront/cart/update', ['handle' => 'shirt-m', 'quantity' => 0])->assertOk();
        $this->postJson('/!/storefront/cart/update', ['handle' => 'cd', 'quantity' => 0])->assertOk();
        Product::create(['handle' => 'poster', 'type' => 'physical', 'amount_cent' => 900, 'name' => 'Poster']);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'poster'])->assertOk();

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
        $this->assertNull($first->fresh()->fulfilled_at);
    }

    /** Another listener failed after the cart was cleared: what is in it now was never paid. */
    public function test_new_goods_can_be_bought_after_the_paid_ones_left_the_cart(): void
    {
        $first = $this->paidButNotDelivered()->fresh();
        $first->forceFill(['meta' => ['storefront_cart_applied' => true] + $first->meta])->save();

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
    }

    /** payments sets `fulfilled_at` before its listeners run: in that moment the cart is still full. */
    public function test_no_second_payment_while_the_first_is_being_delivered(): void
    {
        $first = $this->paidButNotDelivered()->fresh();
        $first->forceFill(['fulfilled_at' => now()])->save();

        $this->orderAgain('already_paid');
        $this->assertSame(1, Payment::count());
    }

    /** A delivery that died half way must not lock the cart for good. */
    public function test_an_old_fulfilment_without_the_cart_mark_does_not_block_a_new_order(): void
    {
        $first = $this->paidButNotDelivered()->fresh();
        $first->forceFill(['fulfilled_at' => now()->subHour()])->save();

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
    }

    public function test_nobody_pays_twice_while_there_is_more_in_stock(): void
    {
        $first = $this->lastUnit(5);
        $this->later();

        // Not paid: the old checkout ends, so only the new one can be paid.
        $this->from('/kasse')->post(self::URL, $this->form)->assertRedirect('https://example.org/fake-2');
        $this->assertSame(Payment::STATUS_EXPIRED, $first->fresh()->status);
        $this->assertSame([5, 1], $this->stock());

        // Paid in the other tab, and the webhook is late.
        $this->later();
        $this->provider->status['fake-2'] = Payment::STATUS_PAID;
        $this->from('/kasse')->post(self::URL, $this->form)->assertRedirect('/kasse')
            ->assertSessionHasErrors(['checkout' => CheckoutGuard::message('already_paid')]);
        $this->assertSame(2, Payment::count());
        $this->assertSame([4, 0], $this->stock());
    }

    public function test_a_checkout_the_provider_keeps_open_is_where_the_same_order_leads(): void
    {
        $first = $this->lastUnit();
        $this->later();
        $this->provider->closable = false;

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-1');

        // A different order cannot have the unit, and the buyer reads why.
        $this->form['shipping']['line1'] = 'Gasse 3';
        $this->from('/kasse')->post(self::URL, $this->form)->assertRedirect('/kasse')
            ->assertSessionHasErrors(['checkout' => CheckoutGuard::message('still_open')]);
        $this->assertSame(1, Payment::count());
        $this->assertSame('held', $first->fresh()->stock_status);
    }

    public function test_an_order_the_provider_never_answered_is_asked_again(): void
    {
        $this->lastUnit(2);
        $this->provider->silent = true;
        $this->form['shipping']['line1'] = 'Gasse 3';
        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasErrors('checkout');
        ProductVariant::where('sku', 'shirt-m')->update(['stock' => 1]);
        $this->provider->silent = false;
        $this->later();

        $this->from('/kasse')->post(self::URL, $this->form)->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
        // The unanswered one ended, only the new one can be paid.
        $this->assertSame([Payment::STATUS_EXPIRED, Payment::STATUS_EXPIRED, Payment::STATUS_OPEN], Payment::orderBy('id')->pluck('status')->all());
        $this->assertSame([1, 1], $this->stock());
    }

    /** A captcha token works once, and one submit is one attempt. */
    public function test_one_submit_passes_the_door_once(): void
    {
        $this->lastUnit();
        $this->later();
        RateLimiter::clear('statamic-payments.checkout.email|'.sha1($this->form['email']));
        config([
            'statamic-payments.protection.captcha.provider' => 'turnstile',
            'statamic-payments.protection.captcha.secret' => 'secret',
            'statamic-payments.protection.rate_limit.per_email' => 1,
        ]);
        Http::fakeSequence()->push(['success' => true])->whenEmpty(Http::response(['success' => false]));

        $this->from('/kasse')->post(self::URL, ['cf-turnstile-response' => 'once'] + $this->form)
            ->assertSessionHasNoErrors()->assertRedirect('https://example.org/fake-2');
    }

    public function test_an_outage_while_closing_starts_no_second_payment(): void
    {
        $this->lastUnit();
        $this->later();
        $this->provider->down = true;

        $this->from('/kasse')->post(self::URL, $this->form)->assertRedirect('/kasse')
            ->assertSessionHasErrors(['checkout' => __('storefront::messages.checkout.unavailable')]);
        $this->assertSame(1, Payment::count());
        $this->assertSame([1, 1], $this->stock());
    }

    public function test_a_refusal_for_another_reason_keeps_the_open_checkout(): void
    {
        $first = $this->lastUnit();
        $this->later();
        config(['statamic-payments.protection.blocklist.emails' => [$this->form['email']]]);

        $this->from('/kasse')->post(self::URL, $this->form)
            ->assertSessionHasErrors(['checkout' => CheckoutGuard::message('blocked_email')]);
        $this->assertSame(Payment::STATUS_OPEN, $first->fresh()->status);
    }

    public function test_the_cart_does_not_ask_for_reservations_while_stock_suffices(): void
    {
        DB::enableQueryLog();
        app(Cart::class)->view();
        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'storefront_cart_id')));
    }
}
