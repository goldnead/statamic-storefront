<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Events\WithdrawalConfirmed;
use Goldnead\StatamicPayments\Legal\Withdrawals;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Withdrawal;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicStorefront\Events\ReturnReceived;
use Goldnead\StatamicStorefront\Integrations\WebhookManager\OrderWebhooks;
use Goldnead\StatamicStorefront\Jobs\SendReturnNotice;
use Goldnead\StatamicStorefront\Mail\ReturnNotice;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Goldnead\WebhookManager\WebhookManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Statamic\Auth\PermissionCache;
use Statamic\Facades\User;

class ReturnsTest extends TestCase
{
    use InteractsWithCheckout;

    private string $url;

    private int $shirt;

    private function shipment(bool $manage = true): Order
    {
        $this->postJson('/!/storefront/cart/add', ['handle' => 'shirt-m'])->assertOk();
        $payment = $this->order();
        $payment->items()->where('product', 'cd')->update(['meta' => json_encode(['digital' => true])]);
        $item = $payment->items()->where('product', 'shirt-m')->sole();
        $this->assertSame(2, $item->quantity);
        $this->shirt = $item->id;
        $gateway = $this->createStub(PaymentGateway::class);
        $gateway->method('provider')->willReturn('fake');
        $gateway->method('fetch')->willReturn(new RemotePayment($payment->provider_id, Payment::STATUS_PAID));
        (new Fulfilment($gateway))->handle($payment->provider_id);
        $order = Order::sole();
        $order->transition('shipped');
        $this->url = cp_route('utilities.orders.returns', ['order' => $order->id]);
        app(PermissionCache::class)->put('editor', collect($manage ? ['access cp', 'manage storefront orders'] : ['access cp', 'access orders utility']));
        $this->actingAs(User::make()->id('editor')->email('editor@example.org'));

        return $order;
    }

    private function line(int $quantity = 1, bool $resellable = true): array
    {
        return ['payment_item_id' => $this->shirt, 'quantity' => $quantity, 'resellable' => $resellable];
    }

    private function refunds(): RefundRequests
    {
        $mock = $this->createMock(RefundRequests::class);
        $mock->method('ownsPayment')->willReturn(true);
        $mock->method('enabled')->willReturn(true);
        $mock->method('pending')->willReturn(false);
        $this->app->instance(RefundRequests::class, $mock);

        return $mock;
    }

    public function test_replay_returns_same_preview_without_repeating_receipt_stock_or_mail(): void
    {
        $this->shipment();
        Event::fake([ReturnReceived::class]);
        $key = $this->getJson($this->url)->json('request_key');
        $this->assertNotSame($key, $this->getJson($this->url)->json('request_key'));
        $data = ['request_key' => $key, 'lines' => [$this->line()]];
        $this->refunds()->expects($this->once())->method('preview')->willReturn(['token' => 'quote', 'amount' => '18 EUR']);
        $first = $this->postJson($this->url, $data)->assertOk()->json();
        $this->postJson($this->url, $data)->assertOk()->assertExactJson($first);
        $this->assertSame($key, ShopReturn::sole()->request_key);
        $this->assertDatabaseCount('shop_return_lines', 1);
        $this->assertSame(4, ProductVariant::sole()->stock);
        Event::assertDispatchedTimes(ReturnReceived::class, 1);
        Mail::assertSent(ReturnNotice::class, 1);
    }

    public function test_confirm_requires_received_return_for_same_order_and_payment(): void
    {
        $order = $this->shipment();
        $requests = $this->refunds();
        $requests->method('preview')->willReturn(['token' => 'quote']);
        $requests->expects($this->never())->method('confirm');
        $this->postJson($this->url, ['lines' => [$this->line()]])->assertOk();
        $return = ShopReturn::sole();
        $key = "storefront.refund.$order->id";
        $saved = session($key);
        foreach (['payment_id', 'return_id'] as $field) {
            $this->withSession([$key => [$field => 999] + $saved])
                ->postJson($this->url.'/confirm', ['token' => 'quote'])->assertConflict();
        }
        $other = ShopReturn::create(['order_id' => $order->id + 1, 'status' => 'received']);
        $this->withSession([$key => ['return_id' => $other->id] + $saved])
            ->postJson($this->url.'/confirm', ['token' => 'quote'])->assertConflict();
        $this->withSession([$key => $saved]);
        $return->update(['status' => 'announced']);
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertConflict();
        $this->assertNull($return->refresh()->refund_requested_at);
        $return->lines()->delete();
        $return->delete();
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertConflict();
    }

    public function test_confirm_claim_survives_session_replay(): void
    {
        $order = $this->shipment();
        $requests = $this->refunds();
        $requests->method('preview')->willReturn(['token' => 'quote']);
        $requests->expects($this->once())->method('confirm');
        $this->postJson($this->url, ['lines' => [$this->line()]])->assertOk();
        $key = "storefront.refund.$order->id";
        $saved = session($key);
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertNoContent();
        $this->assertNotNull(ShopReturn::sole()->refund_requested_at);
        $this->withSession([$key => $saved])->postJson($this->url.'/confirm', ['token' => 'quote'])->assertConflict();
    }

    public function test_two_shirts_sold_partial_then_complete_return_restores_original_stock(): void
    {
        $initial = ProductVariant::sole()->stock;
        $order = $this->shipment();
        $this->assertSame($initial - 2, ProductVariant::sole()->stock);
        $this->assertDatabaseHas('product_stock_movements', [
            'payment_id' => $order->payment_id, 'handle' => 'shirt-m', 'type' => 'sale', 'quantity' => 2,
        ]);
        foreach ([$initial - 1, $initial] as $expected) {
            $id = $this->postJson($this->url, ['lines' => [$this->line()], 'refund' => false])->assertOk()->json('return_id');
            $this->assertSame($expected, ProductVariant::sole()->stock);
            $this->assertDatabaseHas('shop_return_lines', ['return_id' => $id, 'restocked_quantity' => 1]);
        }
    }

    public function test_disabled_stock_at_checkout_never_increases_stock(): void
    {
        config(['statamic-products.manage_stock' => false]);
        $this->shipment();
        config(['statamic-products.manage_stock' => true]);
        $this->postJson($this->url, ['lines' => [$this->line()], 'refund' => false])->assertOk();
        $this->assertSame(5, ProductVariant::sole()->stock);
        $this->assertDatabaseMissing('product_stock_movements', ['type' => 'restock']);
        $this->assertDatabaseHas('shop_return_lines', ['restocked_quantity' => 0]);
    }

    public function test_restock_cannot_exceed_original_sale_across_receipts(): void
    {
        $order = $this->shipment();
        $order->payment->items()->whereKey($this->shirt)->update(['quantity' => 4]);
        foreach ([1, 2, 1] as $quantity) {
            $this->postJson($this->url, ['lines' => [$this->line($quantity)], 'refund' => false])->assertOk();
        }
        $this->assertSame([1, 1, 0], DB::table('shop_return_lines')->orderBy('id')->pluck('restocked_quantity')->all());
        $this->assertSame(5, ProductVariant::sole()->stock);
    }

    public function test_payments_retries_pending_withdrawal_after_migration(): void
    {
        $order = $this->shipment();
        $migration = require __DIR__.'/../../database/migrations/2026_12_21_010000_create_shop_returns.php';
        $migration->down();
        $withdrawal = Withdrawal::create([
            'public_id' => 'W-RETURNS', 'payment_id' => $order->payment_id, 'name' => 'Eva',
            'email' => 'buyer@example.org', 'contact' => 'buyer@example.org', 'order_reference' => 'fake-1',
            'declared_at' => now(), 'confirmed_at' => now(), 'confirmation_event_pending' => true,
        ]);
        $payments = app(Withdrawals::class);
        $this->assertTrue((bool) $payments->confirm($withdrawal)->confirmation_event_pending);
        $migration->up();
        $this->assertFalse((bool) $payments->confirm($withdrawal)->confirmation_event_pending);
        $payments->confirm($withdrawal);
        $this->assertSame($withdrawal->id, ShopReturn::sole()->withdrawal_id);
    }

    public function test_one_shirt_restocks_and_only_its_preview_can_be_confirmed_in_a_second_step(): void
    {
        $order = $this->shipment();
        Event::fake([ReturnReceived::class]);
        $before = ProductVariant::sole()->stock;
        $this->getJson(cp_route('utilities.orders'), ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.returns.action', 'Retoure erfassen');
        $this->getJson(cp_route('utilities.orders'))->assertOk()->assertJsonPath('data.0.returnUrl', $this->url);
        $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'lines')->assertJsonPath('lines.0.remaining', 2);
        $requests = $this->refunds();
        $requests->expects($this->never())->method('confirm');
        $requests->expects($this->once())->method('preview')->with(
            $this->callback(fn (Payment $payment) => $payment->id === $order->payment_id),
            [['payment_item_id' => $this->shirt, 'quantity' => 1]]
        )->willReturn(['amount' => '18,00 EUR', 'token' => 'quote']);
        $this->postJson($this->url, ['lines' => [$this->line()], 'note' => 'OK'])
            ->assertOk()->assertJsonPath('preview.amount', '18,00 EUR')->assertJsonPath('preview.token', 'quote');
        $return = ShopReturn::sole();
        Event::assertDispatched(ReturnReceived::class, fn ($event) => $event->return->is($return));
        $this->assertSame($before + 1, ProductVariant::sole()->stock);
        $this->assertDatabaseHas('product_stock_movements', ['handle' => 'shirt-m', 'quantity' => 1, 'reason' => 'Retoure #'.$return->id]);
        $this->assertSame('partially_returned', $order->refresh()->status);
        $this->assertDatabaseHas('shop_returns', ['status' => 'received', 'note' => 'OK', 'user_id' => 'editor']);
        $this->assertDatabaseHas('shop_order_events', ['from' => 'shipped', 'to' => 'partially_returned', 'user_id' => 'editor']);
        $this->getJson($this->url)->assertJsonPath('lines.0.remaining', 1);
        $this->postJson($this->url.'/confirm', ['token' => 'foreign'])->assertStatus(409);
        $this->refunds()->expects($this->once())->method('confirm')->with($this->isInstanceOf(Payment::class), 'quote');
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertNoContent();
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertStatus(409);
    }

    public function test_damaged_items_are_logged_without_restock_and_each_receipt_mails_once(): void
    {
        $order = $this->shipment();
        $before = ProductVariant::sole()->stock;
        $this->refunds()->expects($this->never())->method('preview');
        foreach (['partially_returned', 'returned'] as $index => $status) {
            $id = $this->postJson($this->url, ['lines' => [$this->line(1, false)], 'refund' => false])->assertOk()->json('return_id');
            (new SendReturnNotice($order->payment_id, $id))->handle();
            Mail::assertSent(ReturnNotice::class, $index + 1);
            Mail::assertSent(ReturnNotice::class, fn ($mail) => $mail->hasTo('buyer@example.org')
                && str_contains($mail->render(), '1 × Shirt') && str_contains($mail->render(), 'separat') && ! str_contains($mail->render(), 'Music'));
            $this->assertDatabaseHas('payment_communications', ['kind' => 'storefront_return_received', 'reference' => $id, 'status' => 'sent']);
            $this->assertDatabaseHas('shop_return_lines', ['return_id' => $id, 'sku' => 'shirt-m', 'resellable' => false]);
            $this->assertSame($status, $order->refresh()->status);
            $filters = base64_encode(json_encode(['storefront_order_status' => compact('status')]));
            $this->getJson(cp_route('utilities.orders', compact('filters')))->assertJsonPath('data.0.label', __('storefront::orders.'.$status));
        }
        $this->assertDatabaseHas('shop_order_events', ['from' => 'partially_returned', 'to' => 'returned']);
        $this->assertSame($before, ProductVariant::sole()->stock);
        $this->assertDatabaseMissing('product_stock_movements', ['type' => 'restock']);
        $this->postJson($this->url, ['lines' => [$this->line()]])->assertUnprocessable();
    }

    public function test_rejects_empty_duplicate_nonphysical_and_excess_quantities_including_stale_forms(): void
    {
        $order = $this->shipment();
        $this->postJson($this->url, ['lines' => [$this->line()], 'refund' => false])->assertOk();
        foreach ([[], [$this->line(0)], [$this->line(-1)], [$this->line(2)], [$this->line(), $this->line()]] as $lines) {
            $this->postJson($this->url, compact('lines'))->assertUnprocessable();
        }
        foreach ($order->payment->items->where('id', '!=', $this->shirt) as $item) {
            $this->postJson($this->url, ['lines' => [['payment_item_id' => $item->id] + $this->line()]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('shop_returns', 1);
    }

    public function test_withdrawal_announces_once_and_receipt_reuses_it(): void
    {
        $order = $this->shipment();
        $withdrawal = new Withdrawal(['id' => 12, 'payment_id' => $order->payment_id]);
        WithdrawalConfirmed::dispatch($withdrawal, null);
        $this->assertDatabaseCount('shop_returns', 0);
        WithdrawalConfirmed::dispatch($withdrawal, $order->payment);
        WithdrawalConfirmed::dispatch($withdrawal, $order->payment);
        $return = ShopReturn::sole();
        $this->assertSame('announced', $return->status);
        $this->assertSame(12, $return->withdrawal_id);
        $this->assertDatabaseCount('shop_return_lines', 0);
        $this->postJson($this->url, ['lines' => [$this->line()], 'refund' => false])->assertJsonPath('return_id', $return->id);
        WithdrawalConfirmed::dispatch($withdrawal, $order->payment);
        $this->assertSame('received', ShopReturn::sole()->status);
    }

    public function test_full_return_emits_webhook_and_survives_preview_failure(): void
    {
        $order = $this->shipment();
        $this->app->instance('webhook-manager', app(WebhookManager::class));
        app(OrderWebhooks::class)->register();
        Event::fake([TriggerDetected::class]);
        $this->refunds()->expects($this->once())->method('preview')->willThrowException(new RuntimeException);
        $this->postJson($this->url, ['lines' => [$this->line(2)]])->assertOk()->assertJsonPath('error', __('storefront::returns.refund_error'));
        $this->assertSame('returned', $order->refresh()->status);
        Event::assertDispatched(TriggerDetected::class, fn ($e) => $e->trigger->triggerHandle === 'storefront.return_received'
            && $e->trigger->payload['return_id'] === ShopReturn::sole()->id && $e->trigger->payload['lines'][0]['quantity'] === 2);
    }

    public function test_restock_and_confirmation_failure_keep_the_receipt(): void
    {
        $this->shipment();
        ProductVariant::query()->update(['sku' => 'renamed']);
        Log::spy();
        $requests = $this->refunds();
        $requests->method('preview')->willReturn(['amount' => '18 EUR', 'token' => 'quote']);
        $requests->expects($this->once())->method('confirm')->willThrowException(new RuntimeException);
        $this->postJson($this->url, ['lines' => [$this->line()]])->assertOk();
        Log::shouldHaveReceived('error')->with('Storefront restock failed', \Mockery::any())->once();
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertStatus(409)->assertJsonPath('message', __('storefront::returns.refund_error'));
        $this->assertSame('received', ShopReturn::sole()->status);
    }

    public function test_all_endpoints_require_management_permission(): void
    {
        $this->shipment(false);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url)->assertForbidden();
        $this->postJson($this->url.'/confirm')->assertForbidden();
    }

    public function test_missing_tables_hide_action_but_allow_shipping_and_listing(): void
    {
        Schema::drop('shop_return_lines');
        Schema::drop('shop_returns');
        $this->shipment();
        $this->getJson(cp_route('utilities.orders'))->assertOk()->assertJsonPath('data.0.status', 'shipped')->assertJsonPath('data.0.returnUrl', null);
        $this->postJson($this->url)->assertStatus(503)->assertJsonPath('message', __('storefront::returns.setup'));
    }

    public function test_rollback_discards_receipt_status_restock_mail_and_event(): void
    {
        $order = $this->shipment();
        Event::fake([ReturnReceived::class]);
        DB::beginTransaction();
        try {
            $this->refunds()->expects($this->never())->method('preview');
            $this->postJson($this->url, ['lines' => [$this->line()]])->assertOk()->assertJsonMissingPath('preview');
            $this->assertSame('partially_returned', $order->refresh()->status);
        } finally {
            DB::rollBack();
        }
        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertDatabaseCount('shop_returns', 0);
        $this->assertDatabaseMissing('product_stock_movements', ['type' => 'restock']);
        Event::assertNotDispatched(ReturnReceived::class);
        Mail::assertNotSent(ReturnNotice::class);
    }

    public function test_multiple_partial_receipts_only_transition_when_status_changes(): void
    {
        $order = $this->shipment();
        $order->payment->items()->where('product', 'cd')->update(['meta' => null]);
        $cd = $order->payment->items()->where('product', 'cd')->sole();
        $line = ['payment_item_id' => $cd->id] + $this->line(1, false);
        foreach ([[$this->line(), $line], [$this->line()], [$line]] as $lines) {
            $this->postJson($this->url, ['lines' => $lines, 'refund' => false])->assertOk();
        }
        $this->assertSame('returned', $order->refresh()->status);
        $this->assertDatabaseCount('shop_order_events', 3);
        $this->assertDatabaseCount('shop_return_lines', 4);
        $this->assertDatabaseMissing('product_stock_movements', ['handle' => 'cd', 'type' => 'restock']);
    }

    public function test_other_brand_cannot_read_receive_or_confirm(): void
    {
        $order = $this->shipment();
        $order->payment->update(['brand_id' => 7]);
        $manager = \Mockery::mock();
        $manager->allows()->multiBrandEnabled()->andReturn(true);
        $manager->allows()->scopeIsDisabled()->andReturn(false);
        $manager->allows()->failMode()->andReturn('open');
        $manager->allows()->hasCurrent()->andReturn(true);
        $manager->allows()->currentId()->andReturn(8);
        $this->app->instance('brand-context', $manager);
        $this->getJson($this->url)->assertNotFound();
        $this->postJson($this->url, ['lines' => [$this->line()]])->assertNotFound();
        $this->postJson($this->url.'/confirm', ['token' => 'quote'])->assertNotFound();
        $this->assertDatabaseCount('shop_returns', 0);
    }

    public function test_withdrawal_only_announces_for_orders_with_returnable_status(): void
    {
        $order = $this->shipment();
        foreach (['paid', 'packed', 'cancelled', 'returned', 'partially_returned'] as $index => $status) {
            $order->forceFill(['status' => $status])->save();
            WithdrawalConfirmed::dispatch(new Withdrawal(['id' => $index + 1, 'payment_id' => $order->payment_id]), $order->payment);
        }
        $this->assertSame(5, ShopReturn::sole()->withdrawal_id);
    }
}
