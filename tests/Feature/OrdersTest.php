<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\PaymentCommunication;
use Goldnead\StatamicStorefront\Events\OrderPacked;
use Goldnead\StatamicStorefront\Events\OrderShipped;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\ShippingTemplate;
use Goldnead\StatamicStorefront\Integrations\WebhookManager\OrderWebhooks;
use Goldnead\StatamicStorefront\Jobs\SendOrderConfirmation;
use Goldnead\StatamicStorefront\Jobs\SendShippingNotice;
use Goldnead\StatamicStorefront\Mail\OrderConfirmation;
use Goldnead\StatamicStorefront\Mail\ShippingNotice;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Goldnead\WebhookManager\WebhookManager;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Statamic\Auth\PermissionCache;
use Statamic\Facades\Permission;
use Statamic\Facades\User;

class OrdersTest extends TestCase
{
    use InteractsWithCheckout;

    private function editor(bool $manage = true): void
    {
        $user = User::make()->id('editor')->email('editor@example.org');
        app(PermissionCache::class)->put('editor', collect($manage ? ['access cp', 'manage storefront orders'] : ['access cp', 'access orders utility']));
        $this->actingAs($user);
    }

    private function paid(): Order
    {
        PaymentPaid::dispatch($this->order());

        return Order::sole();
    }

    public function test_inertia_page_supplies_listing_actions_and_status_filter(): void
    {
        $this->editor();
        $this->getJson(cp_route('utilities.orders'), ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('component', 'storefront::Orders')
            ->assertJsonPath('props.listingUrl', cp_route('utilities.orders'))
            ->assertJsonPath('props.packingListUrl', cp_route('utilities.orders.packing-list'))
            ->assertJsonPath('props.actionUrl', cp_route('utilities.orders.actions'))
            ->assertJsonFragment(['handle' => 'storefront_order_status']);
    }

    public function test_optional_shipping_template_is_registered_and_used(): void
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
        app(ShippingTemplate::class)->register();
        $this->assertSame('storefront_shipping_notice', $registry->definition['slug']);
        $this->assertSame(OrderShipped::class, $registry->definition['event']);
        $this->assertSame(['items', 'carrier', 'tracking_number', 'tracking_url'], array_keys($registry->definition['placeholders']));
        $template = $this->createMock(ShippingTemplate::class);
        $template->expects($this->once())->method('render')->willReturnCallback(function ($data) {
            $this->assertStringContainsString('2 × Music', $data['items']);
            $this->assertSame('', $data['tracking_url']);

            return ['subject' => 'Versand', 'html' => '<p>Versand</p>'];
        });
        $this->app->instance(ShippingTemplate::class, $template);
        $this->paid()->transition('shipped');
        Mail::assertSent(ShippingNotice::class, fn ($mail) => $mail->render() === '<p>Versand</p>');
    }

    public function test_physical_payment_appears_once_under_open_and_can_be_filtered(): void
    {
        $order = $this->paid();
        PaymentPaid::dispatch($order->payment);
        $this->assertDatabaseCount('shop_orders', 1);
        $this->editor();
        Permission::boot();
        $this->assertNotNull(Permission::get('manage storefront orders'));
        $url = cp_route('utilities.orders');
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonCount(6, 'meta.columns')->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('data.0.buyer', 'Eva Muster')->assertJsonPath('data.0.total', '57,90 EUR')
            ->assertJsonPath('data.0.paymentUrl', cp_route('utilities.index').'/payments/'.$order->payment_id);

        $open = base64_encode(json_encode(['storefront_order_status' => ['status' => 'open']]));
        $url .= '?'.http_build_query(['filters' => $open]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.status', 'paid');
        $order->transition('packed');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.status', 'packed');
        $order->transition('shipped');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $filters = base64_encode(json_encode(['storefront_order_status' => ['status' => 'shipped']]));
        $this->getJson(cp_route('utilities.orders', compact('filters')))->assertOk()->assertJsonPath('data.0.status', 'shipped');
    }

    public function test_payment_without_storefront_metadata_is_ignored(): void
    {
        $payment = $this->order();
        $payment->update(['meta' => []]);
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseCount('shop_orders', 0);
    }

    public function test_digital_items_and_shipping_fee_do_not_create_an_order(): void
    {
        $payment = $this->order();
        $payment->items()->where('kind', '!=', 'shipping')->update(['meta' => json_encode(['digital' => true])]);
        PaymentPaid::dispatch($payment);
        $this->assertDatabaseCount('shop_orders', 0);
    }

    public function test_utility_and_actions_require_manage_permission(): void
    {
        $order = $this->paid();
        $this->editor(false);
        $this->get(cp_route('utilities.orders.delivery-note', ['order' => $order->id]))->assertForbidden();
        $this->get(cp_route('utilities.orders.packing-list'))->assertForbidden();
        $this->post(cp_route('utilities.orders.packing-list.pack'), ['ids' => (string) $order->id])->assertForbidden();
        $this->get(cp_route('utilities.orders'))->assertForbidden();
        $this->getJson(cp_route('utilities.orders'))->assertForbidden();
        $this->postJson(cp_route('utilities.orders.actions.list'), ['selections' => [$order->id]])->assertForbidden();
        foreach (['pack_order', 'ship_order', 'cancel_order'] as $action) {
            $this->postJson(cp_route('utilities.orders.actions'), ['action' => $action, 'selections' => [$order->id], 'values' => []])->assertForbidden();
        }
        $this->assertDatabaseCount('shop_order_events', 0);
    }

    public function test_other_brand_is_excluded_from_listing_and_actions(): void
    {
        $order = $this->paid();
        $order->payment->update(['brand_id' => 7]);
        $this->app->instance('brand-context', new class
        {
            public function multiBrandEnabled(): bool
            {
                return true;
            }

            public function hasCurrent(): bool
            {
                return true;
            }

            public function currentId(): int
            {
                return 8;
            }
        });
        $this->editor();
        $this->getJson(cp_route('utilities.orders'))->assertOk()->assertJsonCount(0, 'data');
        $this->get(cp_route('utilities.orders.delivery-note', ['order' => $order->id]))->assertNotFound();
        $this->get(cp_route('utilities.orders.packing-list', ['ids' => (string) $order->id]))->assertOk()->assertDontSee('Eva Muster');
        $this->post(cp_route('utilities.orders.packing-list.pack'), ['ids' => (string) $order->id])->assertRedirect();
        $this->postJson(cp_route('utilities.orders.actions'), ['action' => 'pack_order', 'selections' => [$order->id]])->assertNotFound();
        $this->assertSame('paid', $order->refresh()->status);
    }

    public function test_bulk_shipping_isolates_queue_failure_and_reports_count(): void
    {
        $order = $this->paid();
        $payment = $order->payment->replicate(['provider_id', 'checkout_key']);
        $payment->provider_id = 'fake-2';
        $payment->save();
        $second = Order::create(['payment_id' => $payment->id]);
        $this->editor();
        Event::fake([OrderShipped::class]);
        $attempts = [];
        Bus::partialMock()->shouldReceive('dispatch')->twice()->andReturnUsing(function (SendShippingNotice $job) use (&$attempts, $order) {
            $attempts[] = [$job->paymentId, DB::transactionLevel(), $job->afterCommit];
            if ($job->paymentId === $order->payment_id) {
                throw new RuntimeException('Queue offline');
            }
        });
        $this->postJson(cp_route('utilities.orders.actions'), [
            'action' => 'ship_order', 'selections' => [$order->id, $second->id], 'values' => [],
        ])->assertOk()->assertJsonPath('success', false)
            ->assertJsonPath('message', __('storefront::orders.failed', ['count' => 1, 'total' => 2]));
        $this->assertSame([[$order->payment_id, 1, false], [$second->payment_id, 1, false]], $attempts);
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertNull($order->shipped_at);
        $this->assertSame('shipped', $second->refresh()->status);
        $this->assertDatabaseCount('shop_order_events', 1);
        $this->assertDatabaseHas('shop_order_events', ['order_id' => $second->id]);
        Event::assertDispatchedTimes(OrderShipped::class, 1);
        Event::assertDispatched(OrderShipped::class, fn ($event) => $event->order->is($second));
    }

    public function test_bulk_shipping_skips_stale_selection_without_undoing_success(): void
    {
        $order = $this->paid();
        $payment = $order->payment->replicate(['provider_id', 'checkout_key']);
        $payment->provider_id = 'fake-2';
        $payment->save();
        $second = Order::create(['payment_id' => $payment->id]);
        $second->transition('cancelled');
        $this->editor();
        Event::fake([OrderShipped::class]);
        Queue::fake();
        $this->postJson(cp_route('utilities.orders.actions'), [
            'action' => 'ship_order', 'selections' => [$order->id, $second->id], 'values' => [],
        ])->assertOk()->assertJsonPath('success', false)->assertJsonPath('message', 'Statusänderung fehlgeschlagen (1 von 2).');
        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertSame('cancelled', $second->refresh()->status);
        $this->assertDatabaseCount('shop_order_events', 2);
        Queue::assertPushed(SendShippingNotice::class, 1);
        Event::assertDispatchedTimes(OrderShipped::class, 1);
    }

    public function test_rollback_discards_events_and_queued_notice_skips_unshipped_order(): void
    {
        $order = $this->paid();
        Event::fake([OrderPacked::class, OrderShipped::class]);
        Queue::fake();
        DB::beginTransaction();
        try {
            $order->transition('packed');
            $order->transition('shipped');
            Queue::assertPushed(SendShippingNotice::class);
        } finally {
            DB::rollBack();
        }
        Event::assertNotDispatched(OrderPacked::class);
        Event::assertNotDispatched(OrderShipped::class);
        Queue::pushed(SendShippingNotice::class)->sole()->handle();
        Mail::assertNotSent(ShippingNotice::class);
        $this->assertSame(0, PaymentCommunication::where('kind', 'storefront_shipping_notice')->count());
    }

    public function test_notice_run_before_status_commit_waits_instead_of_dropping_mail(): void
    {
        $order = $this->paid();

        $early = (new SendShippingNotice($order->payment_id))->withFakeQueueInteractions();
        $early->handle();
        $early->assertReleased(15);
        Mail::assertNotSent(ShippingNotice::class);

        $order->transition('shipped');
        (new SendShippingNotice($order->payment_id))->handle();
        Mail::assertSent(ShippingNotice::class, 1);
    }

    public function test_mail_jobs_timeout_before_lock_expiry(): void
    {
        foreach ([new SendOrderConfirmation(1), new SendShippingNotice(1)] as $job) {
            $this->assertSame(60, $job->timeout);
        }
    }

    public function test_suppressed_mails_are_logged_as_failed_without_retry(): void
    {
        $payment = $this->order();
        // Explicit mock: Facade::shouldReceive on the mail fake breaks with prefer-lowest.
        Mail::swap($mailer = \Mockery::mock(MailManager::class));
        $mailer->shouldReceive('to')->twice()->andReturnSelf();
        $mailer->shouldReceive('send')->twice()->andReturnNull();
        PaymentPaid::dispatch($payment);
        Order::sole()->transition('shipped');
        foreach (['storefront_order_confirmation', 'storefront_shipping_notice'] as $kind) {
            $log = PaymentCommunication::where('kind', $kind)->sole();
            $this->assertSame('failed', $log->status);
            $this->assertSame('suppressed', $log->meta['reason']);
        }
    }

    public function test_listing_actions_match_each_status(): void
    {
        $order = $this->paid();
        $this->editor();
        $filters = base64_encode(json_encode(['storefront_order_status' => ['status' => 'all']]));
        $url = cp_route('utilities.orders').'?'.http_build_query(compact('filters'));
        foreach (['paid' => ['pack_order', 'ship_order', 'cancel_order'], 'packed' => ['ship_order', 'cancel_order'], 'shipped' => [], 'cancelled' => []] as $status => $expected) {
            $order->forceFill(['status' => $status])->save();
            $actions = $this->getJson($url)->assertOk()->json('data.0.actions');
            $this->assertIsArray($actions);
            $this->assertEqualsCanonicalizing($expected, array_column($actions, 'handle'));
        }
    }

    public function test_missing_orders_table_preserves_cart_cleanup_and_confirmation(): void
    {
        $payment = $this->order();
        Schema::drop('shop_orders');
        Log::spy();
        PaymentPaid::dispatch($payment);
        PaymentPaid::dispatch($payment);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'shop_orders'))->once();
        $this->assertDatabaseCount('storefront_cart_lines', 0);
        Mail::assertSent(OrderConfirmation::class, 1);
    }

    public function test_actions_record_actor_and_dispatch_order_events(): void
    {
        $order = $this->paid();
        $this->editor();
        Event::fake([OrderPacked::class, OrderShipped::class]);
        $url = cp_route('utilities.orders.actions');
        $data = ['selections' => [$order->id], 'values' => []];
        $this->postJson($url.'/list', $data)->assertOk()->assertJsonFragment(['handle' => 'pack_order']);
        $this->postJson($url, ['action' => 'pack_order'] + $data)->assertOk()->assertJsonPath('success', true);
        $this->postJson($url, ['action' => 'ship_order', 'values' => ['tracking_number' => '007']] + $data)->assertOk()->assertJsonPath('success', true);
        $this->assertSame('007', $order->refresh()->tracking_number);
        $this->assertNotNull($order->shipped_at);
        foreach (['paid' => 'packed', 'packed' => 'shipped'] as $from => $to) {
            $this->assertDatabaseHas('shop_order_events', ['order_id' => $order->id, 'from' => $from, 'to' => $to, 'user_id' => 'editor']);
        }
        Event::assertDispatched(OrderPacked::class, fn ($event) => $event->order->is($order) && $event->order->status === 'packed');
        Event::assertDispatched(OrderShipped::class, fn ($event) => $event->order->is($order) && $event->order->status === 'shipped');
    }

    public function test_cancellation_only_changes_order_and_is_final(): void
    {
        $order = $this->paid();
        $payment = $order->payment->getAttributes();
        $this->editor();
        $this->postJson(cp_route('utilities.orders.actions'), ['action' => 'cancel_order', 'selections' => [$order->id], 'values' => []])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame($payment, $order->payment->refresh()->getAttributes());
        $this->assertDatabaseHas('shop_order_events', ['from' => 'paid', 'to' => 'cancelled']);
        $this->expectException(ValidationException::class);
        $order->transition('shipped');
    }

    public function test_packed_order_can_be_cancelled_but_not_reopened(): void
    {
        $order = $this->paid();
        $order->transition('packed');
        try {
            $order->transition('paid');
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $order->transition('cancelled');
        $this->assertDatabaseCount('shop_order_events', 2);
        $this->assertDatabaseHas('shop_order_events', ['from' => 'packed', 'to' => 'cancelled', 'user_id' => null]);
    }

    public function test_tracking_url_rejects_javascript(): void
    {
        $order = $this->paid();
        $this->editor();
        $this->postJson(cp_route('utilities.orders.actions'), [
            'action' => 'ship_order', 'selections' => [$order->id], 'values' => ['tracking_url' => 'javascript:alert(1)'],
        ])->assertUnprocessable()->assertJsonValidationErrors('tracking_url');
        $this->assertDatabaseCount('shop_order_events', 0);
        Mail::assertNotSent(ShippingNotice::class);
    }

    public function test_direct_shipping_sends_and_logs_only_once_even_on_retry(): void
    {
        $order = $this->paid();
        $stale = $order->fresh();
        Queue::fake();
        $order->transition('shipped', null, ['carrier' => 'DHL', 'tracking_number' => '00123', 'tracking_url' => 'https://example.org/track']);
        try {
            $stale->transition('shipped');
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertDatabaseCount('shop_order_events', 1);
        $this->assertDatabaseHas('shop_order_events', ['from' => 'paid', 'to' => 'shipped']);
        $job = Queue::pushed(SendShippingNotice::class)->sole();
        $job->handle();
        $job->handle();
        Mail::assertSent(ShippingNotice::class, 1);
        Mail::assertSent(ShippingNotice::class, function ($mail) {
            $html = $mail->render();
            foreach (['2 × Music', 'Shirt', 'DHL', '00123', 'href="https://example.org/track"'] as $text) {
                $this->assertStringContainsString($text, $html);
            }

            return $mail->hasTo('buyer@example.org');
        });
        $log = PaymentCommunication::where('kind', 'storefront_shipping_notice')->sole();
        $this->assertSame('sent', $log->status);
        $this->assertSame($order->payment_id, $log->payment_id);
    }

    public function test_webhook_manager_receives_both_order_events(): void
    {
        $manager = app(WebhookManager::class);
        $this->app->instance('webhook-manager', $manager);
        app(OrderWebhooks::class)->register();
        Event::fake([TriggerDetected::class]);
        $order = $this->paid();
        foreach (['packed', 'shipped'] as $status) {
            $order->transition($status);
            $handle = 'storefront.order_'.$status;
            $this->assertNotNull($manager->triggers()->get($handle));
            Event::assertDispatched(TriggerDetected::class, fn ($event) => $event->trigger->triggerHandle === $handle
                && $event->trigger->payload['order_id'] === $order->id);
        }
    }

    private function duplicateOrder(Order $order): Order
    {
        $payment = $order->payment->replicate(['provider_id', 'checkout_key']);
        $payment->provider_id = 'fake-2';
        $payment->name = 'Tom Test';
        $payment->save();
        foreach ($order->payment->items as $item) {
            $payment->items()->save($item->replicate());
        }

        return Order::create(['payment_id' => $payment->id]);
    }

    public function test_delivery_note_prints_physical_lines_and_address_without_prices(): void
    {
        $order = $this->paid();
        $this->editor();
        config(['storefront.shop_name' => 'Shop Test']);
        $url = cp_route('utilities.orders.delivery-note', ['order' => $order->id]);
        $this->getJson(cp_route('utilities.orders'))->assertJsonPath('data.0.deliveryNoteUrl', $url);
        $order->payment->items()->where('kind', 'shipping')->update(['name' => 'Shipping fee']);
        $this->get($url)->assertOk()->assertSeeText(['Shop Test', 'Leo Muster', 'Gasse 2', 'Haus B', '1010 Wien', 'AT',
            'Lieferschein #'.$order->id, $order->created_at->format('d.m.Y'), 'shirt-m', 'Shirt (m)'])
            ->assertSeeInOrder(['<td>cd</td>', '<td>Music</td>', '<td class="number">2</td>'], false)
            ->assertDontSee(['Shipping fee', '15,00', '18,00', '30,00', '9,90', '57,90', '1500', '1800', '3000', 'EUR', '€', '$'])
            ->assertSee(['window.print()', '@media print', 'A4']);
    }

    public function test_documents_exclude_digital_lines_and_note_falls_back_to_buyer(): void
    {
        $order = $this->paid();
        $order->payment->update(['meta' => array_diff_key($order->payment->meta, ['shipping_address' => true])]);
        $order->payment->items()->where('product', 'cd')->update(['meta' => json_encode(['digital' => true])]);
        $this->editor();
        $this->get(cp_route('utilities.orders.delivery-note', ['order' => $order->id]))
            ->assertOk()->assertSeeText([config('app.name'), 'Eva Muster', 'buyer@example.org', 'shirt-m'])->assertDontSee('Music');
        $this->get(cp_route('utilities.orders.packing-list'))->assertOk()->assertDontSee('Music');
    }

    public function test_packing_list_totals_by_sku_counts_orders_and_defaults_to_paid(): void
    {
        $order = $this->paid();
        $second = $this->duplicateOrder($order);
        $second->transition('packed');
        $this->editor();
        $this->get(cp_route('utilities.orders.packing-list'))->assertOk()->assertSee('Eva Muster')->assertDontSee('Tom Test');
        $this->get(cp_route('utilities.orders.packing-list', ['ids' => (string) $second->id]))
            ->assertOk()->assertSee('Tom Test')->assertDontSee('Eva Muster');
        $this->get(cp_route('utilities.orders.packing-list', ['ids' => $order->id.','.$second->id]))
            ->assertOk()->assertSee(['Eva Muster', 'Tom Test', 'Alle als verpackt markieren'])
            ->assertSee('name="_token"', false)
            ->assertViewHas('rows', fn ($rows) => count($rows) === 2 && $rows['cd']['quantity'] === 4
                && count($rows['cd']['orders']) === 2 && $rows['shirt-m']['quantity'] === 2)
            ->assertSeeInOrder(['<td>cd</td>', '<td>Music</td>', '<td class="number">4</td>', '<td class="number">2</td>'], false);
    }

    public function test_packing_list_submits_1200_orders_in_one_field_and_flashes_the_selection_once(): void
    {
        $first = $this->paid();
        $payment = $first->payment;
        for ($i = 2; $i <= 1200; $i++) {
            $copy = $payment->replicate(['provider_id', 'checkout_key']);
            $copy->provider_id = 'fake-'.$i;
            $copy->save();
            Order::create(['payment_id' => $copy->id]);
        }

        $this->editor();
        $url = cp_route('utilities.orders.packing-list');
        $ids = Order::orderBy('id')->pluck('id')->all();
        $csv = implode(',', $ids);
        $html = $this->get($url)->assertOk()->assertDontSee('name="ids[]"', false)->getContent();
        preg_match_all('/name="ids" value="([^"]+)"/', $html, $fields);
        $this->assertSame([$csv], $fields[1]);

        $this->post(cp_route('utilities.orders.packing-list.pack'), ['ids' => $fields[1][0]])
            ->assertRedirect($url)->assertSessionHas('packing_list_ids', $ids);
        $this->assertSame(1200, Order::where('status', 'packed')->count());
        $this->get($url)->assertOk()->assertViewHas('orders', fn ($orders) => $orders->modelKeys() === $ids);
        $this->get($url)->assertOk()->assertViewHas('orders', fn ($orders) => $orders->isEmpty());
    }

    public function test_document_routes_reject_invalid_order_ids(): void
    {
        $order = $this->paid();
        $this->editor();
        $pack = cp_route('utilities.orders.packing-list.pack');
        foreach ([true, [true], 1.5, -1, 'true', '1.5', '-1', '0', '1,,2', '1,2x', ''] as $ids) {
            $this->postJson($pack, ['ids' => $ids])->assertUnprocessable();
            if (is_string($ids) || is_array($ids)) {
                $this->get(cp_route('utilities.orders.packing-list', ['ids' => $ids]))->assertUnprocessable();
            }
        }
        $this->post($pack, ['ids' => '1,-1'])->assertUnprocessable();
        $this->assertSame('paid', $order->refresh()->status);
    }

    public function test_pack_continues_after_a_listener_throws_on_the_first_commit(): void
    {
        $first = $this->paid();
        $second = $this->duplicateOrder($first);
        $this->editor();
        $events = [];
        Event::listen(OrderPacked::class, function (OrderPacked $event) use (&$events, $first) {
            $events[] = $event->order->id;
            if ($event->order->is($first)) {
                throw new RuntimeException('Listener failed');
            }
        });

        $this->post(cp_route('utilities.orders.packing-list.pack'), ['ids' => $first->id.','.$second->id])
            ->assertRedirect()->assertSessionHas('packed_message', 'Als verpackt markiert: 2 Fehler bei der Verarbeitung: 1');
        $this->assertSame([$first->id, $second->id], $events);
        $this->assertSame('packed', $first->refresh()->status);
        $this->assertSame('packed', $second->refresh()->status);
        $this->assertDatabaseCount('shop_order_events', 2);
    }

    public function test_document_routes_require_both_order_tables(): void
    {
        $this->editor();
        foreach (['shop_order_events', 'shop_orders'] as $table) {
            Schema::rename($table, 'missing_table');
            $message = __('storefront::orders.setup');
            $this->getJson(cp_route('utilities.orders.delivery-note', ['order' => 1]))->assertStatus(503)->assertJsonPath('message', $message);
            $this->getJson(cp_route('utilities.orders.packing-list'))->assertStatus(503)->assertJsonPath('message', $message);
            $this->postJson(cp_route('utilities.orders.packing-list.pack'), ['ids' => '1'])->assertStatus(503)->assertJsonPath('message', $message);
            Schema::rename('missing_table', $table);
        }
    }

    public function test_pack_skips_shipped_and_logs_paid_transition_once(): void
    {
        $order = $this->paid();
        $second = $this->duplicateOrder($order);
        $second->transition('shipped');
        $this->editor();
        $ids = ['ids' => $order->id.','.$second->id];
        $url = cp_route('utilities.orders.packing-list.pack');
        $this->postJson($url)->assertUnprocessable();
        $this->post($url, $ids)->assertRedirect(cp_route('utilities.orders.packing-list'))
            ->assertSessionHas('packed_message', 'Als verpackt markiert: 1');
        $this->get(cp_route('utilities.orders.packing-list'))->assertOk()
            ->assertSeeText(['Als verpackt markiert: 1', 'Eva Muster', 'Tom Test'])->assertDontSee('Alle als verpackt markieren');
        $this->post($url, $ids)->assertSessionHas('packed_message', 'Als verpackt markiert: 0');
        $this->assertSame('packed', $order->refresh()->status);
        $this->assertSame('shipped', $second->refresh()->status);
        $this->assertDatabaseCount('shop_order_events', 2);
        $this->assertDatabaseHas('shop_order_events', ['order_id' => $order->id, 'from' => 'paid', 'to' => 'packed', 'user_id' => 'editor']);
    }

    public function test_all_tab_includes_shipped_and_cancelled_without_a_filter(): void
    {
        $order = $this->paid();
        $this->duplicateOrder($order)->transition('cancelled');
        $order->transition('shipped');
        $this->editor();
        foreach ([[], ['storefront_order_status' => ['status' => 'all']]] as $filters) {
            $url = cp_route('utilities.orders', ['filters' => base64_encode(json_encode($filters))]);
            $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')
                ->assertJsonFragment(['status' => 'shipped'])->assertJsonFragment(['status' => 'cancelled']);
        }
    }
}
