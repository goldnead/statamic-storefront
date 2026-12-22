<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Jobs\ConfirmStockAlert;
use Goldnead\StatamicStorefront\Jobs\SendStockAlert;
use Goldnead\StatamicStorefront\Mail\StockAlertMail;
use Goldnead\StatamicStorefront\Models\StockAlert;
use Goldnead\StatamicStorefront\Support\Products;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Antlers;
use Statamic\Facades\Site;

class StockAlertTest extends TestCase
{
    use InteractsWithCheckout { setUp as private setUpCheckout; }

    protected function setUp(): void
    {
        $this->setUpCheckout();
        // Multiple HTTP requests share one application and its termination callbacks.
        Bus::withoutDispatchingAfterResponses();
        Site::setSites(['default' => ['url' => '/', 'locale' => 'de_DE'], 'english' => ['url' => 'https://en.example.org/', 'locale' => 'en_US']]);
        Site::setCurrent('default');
    }

    private const ALERT = '/!/storefront/stock-alert';

    private const DATA = ['email' => 'Buyer@Example.org', 'handle' => 'cd'];

    private const SEND = 'storefront:send-stock-alerts';

    private function stock(?int $count): void
    {
        Product::where('handle', 'cd')->firstOrFail()->update(['stock' => $count]);
    }

    private function subscribe(): StockAlertMail
    {
        $this->stock(0);
        $this->post(self::ALERT, self::DATA)->assertOk()->assertSee('Schau in dein Postfach');
        Mail::assertSent(StockAlertMail::class, 1);

        return Mail::sent(StockAlertMail::class)->first();
    }

    public function test_double_opt_in_and_single_delivery(): void
    {
        $this->from('/music');
        $mail = $this->subscribe();
        $this->assertTrue($mail->hasTo('buyer@example.org'));
        $this->assertStringContainsString($mail->confirmUrl, $mail->render());
        $this->assertSame(hash('sha256', basename($mail->confirmUrl)), StockAlert::sole()->token_hash);
        $this->get($mail->confirmUrl)->assertOk()->assertSee('noindex')->assertSee('method="post"', false);
        $this->assertNull(StockAlert::sole()->confirmed_at);
        $this->stock(1);
        $this->artisan(self::SEND)->assertSuccessful();
        Mail::assertSent(StockAlertMail::class, 1);
        $this->stock(0);
        $this->post($mail->confirmUrl)->assertOk();
        $this->assertNotNull(StockAlert::sole()->confirmed_at);
        $this->travel(11)->minutes();
        $this->post(self::ALERT, self::DATA)->assertSee('Schau in dein Postfach');
        $this->artisan(self::SEND)->assertSuccessful();
        Mail::assertSent(StockAlertMail::class, 1);
        $this->stock(3);
        app()->setLocale('en');
        $this->artisan(self::SEND)->assertSuccessful();
        $this->artisan(self::SEND)->assertSuccessful();
        Mail::assertSent(StockAlertMail::class, 2);
        $notice = Mail::sent(StockAlertMail::class)->last();
        $this->assertNull($notice->confirmUrl);
        $this->assertSame('Music ist wieder da!', $notice->subject);
        $this->assertStringContainsString(url('/music'), $notice->render());
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
        $this->get($notice->unsubscribeUrl)->assertOk();
    }

    public function test_mail_links_to_the_requested_variant(): void
    {
        $this->from('/music?a=1&variant=5-other#shop');
        $this->subscribe();
        $this->assertSame(url('/music').'?a=1&variant=cd#shop', StockAlert::sole()->page_url);
    }

    public function test_same_response_and_rotation_only_after_ten_minutes(): void
    {
        $this->stock(0);
        $this->from('https://outside.example/test');
        $first = $this->post(self::ALERT, self::DATA + ['page_url' => 'https://outside.example/'])->assertOk();
        $mail = Mail::sent(StockAlertMail::class)->first();
        $this->assertNull(StockAlert::sole()->page_url);
        $this->travel(10)->minutes();
        $again = $this->post(self::ALERT, ['email' => 'buyer@example.org'] + self::DATA);
        $this->assertSame($first->getContent(), $again->getContent());
        Mail::assertSent(StockAlertMail::class, 1);
        $this->travel(1)->seconds();
        $this->post(self::ALERT, self::DATA)->assertOk();
        Mail::assertSent(StockAlertMail::class, 2);
        $this->post($mail->confirmUrl)->assertNotFound();
        $this->post($mail->unsubscribeUrl)->assertOk();
        $this->assertNull(StockAlert::sole()->confirmed_at);
        $this->post(Mail::sent(StockAlertMail::class)->last()->confirmUrl)->assertOk();
        $this->assertNotNull(StockAlert::sole()->confirmed_at);
    }

    public function test_unsubscribe_requires_post_and_rejects_tampering(): void
    {
        $mail = $this->subscribe();
        $this->post($mail->confirmUrl.'x')->assertNotFound();
        $this->assertNull(StockAlert::sole()->confirmed_at);
        $this->post($mail->confirmUrl)->assertOk();
        $this->post($mail->unsubscribeUrl.'x')->assertForbidden();
        $this->get($mail->unsubscribeUrl)->assertOk()->assertSee('noindex')->assertSee('method="post"', false);
        $this->assertDatabaseCount('storefront_stock_alerts', 1);
        $this->post($mail->unsubscribeUrl)->assertOk();
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
    }

    public function test_registration_filters_and_rate_limit(): void
    {
        foreach (['cd', 'shirt', 'shirt-m', 'missing'] as $handle) {
            $this->post(self::ALERT, ['handle' => $handle] + self::DATA)->assertOk()->assertSee('Schau in dein Postfach');
        }
        $this->stock(0);
        $this->post(self::ALERT, self::DATA + ['website' => 'spam'])->assertOk();
        $this->post(self::ALERT, self::DATA)->assertStatus(429);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
    }

    public function test_form_and_sold_out_variants(): void
    {
        $tag = fn ($handle) => (string) Antlers::parse('{{ shop:stock_alert_form handle="'.$handle.'" }}', trusted: true);
        $this->assertSame('', $tag('cd'));
        $this->assertSame('', $tag('shirt'));
        $this->stock(0);
        $this->assertStringContainsString('value="cd"', $tag('cd'));
        Product::where('handle', 'shirt')->first()->variants()->create(['sku' => 'shirt-s', 'options' => ['size' => 's'], 'stock' => 0]);
        $form = $tag('shirt');
        foreach (['<select', 'value="shirt-s"', 'name="_token"', 'name="website"', 'name="email"', __('storefront::alerts.privacy')] as $part) {
            $this->assertStringContainsString($part, $form);
        }
        $this->assertStringNotContainsString('shirt-m', $form);
        $this->post(self::ALERT, ['handle' => 'shirt-s'] + self::DATA)->assertOk();
        $this->assertSame('shirt-s', StockAlert::sole()->handle);
    }

    public function test_cleanup_and_discontinued_products(): void
    {
        $mail = $this->subscribe();
        $this->post(self::ALERT, ['email' => 'second@example.org'] + self::DATA);
        $this->post($mail->confirmUrl)->assertOk();
        $this->travel(8)->days();
        $this->artisan('storefront:prune-carts')->assertSuccessful();
        $this->assertSame('buyer@example.org', StockAlert::sole()->email);
        $this->travel(12)->months();
        $this->artisan('storefront:prune-carts')->assertSuccessful();
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
        $this->post(self::ALERT, self::DATA)->assertOk();
        $this->assertDatabaseCount('storefront_stock_alerts', 1);
        Product::where('handle', 'cd')->update(['active' => false]);
        $this->artisan(self::SEND)->assertSuccessful();
        $this->assertDatabaseCount('storefront_stock_alerts', 1);
        Product::where('handle', 'cd')->delete();
        $this->artisan(self::SEND)->assertSuccessful();
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
    }

    public function test_queue_claim_recovery_and_schedule(): void
    {
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, self::SEND) && $event->expression === '*/10 * * * *' && $event->withoutOverlapping));
        $mail = $this->subscribe();
        $this->post($mail->confirmUrl)->assertOk();
        $this->stock(null);
        Queue::fake();
        $this->artisan(self::SEND)->assertSuccessful();
        $this->artisan(self::SEND)->assertSuccessful();
        Queue::assertPushed(SendStockAlert::class, 1);
        $old = Queue::pushed(SendStockAlert::class)->first();
        $this->travel(61)->minutes();
        $this->artisan(self::SEND)->assertSuccessful();
        Queue::assertPushed(SendStockAlert::class, 2);
        app()->call([$old, 'handle']);
        $old->failed(null);
        $this->assertNotNull(StockAlert::sole()->claimed_at);
        Queue::pushed(SendStockAlert::class)->last()->failed(null);
        $this->assertNull(StockAlert::sole()->claimed_at);
        $this->travel(10)->minutes();
        $this->artisan(self::SEND)->assertSuccessful();
        $job = Queue::pushed(SendStockAlert::class)->last();
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        Mail::assertSent(StockAlertMail::class, 2);
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
    }

    public function test_missing_table_is_optional(): void
    {
        Schema::drop('storefront_stock_alerts');
        $this->stock(0);
        $this->assertSame('', (string) Antlers::parse('{{ shop:stock_alert_form handle="cd" }}', trusted: true));
        $this->post(self::ALERT, self::DATA)->assertOk();
        Mail::assertNothingSent();
        foreach ([self::SEND, 'storefront:prune-carts'] as $command) {
            $this->artisan($command)->expectsOutput(__('storefront::alerts.missing'))->assertSuccessful();
        }
    }

    public function test_worker_rechecks_stock_and_cancellation(): void
    {
        $mail = $this->subscribe();
        $this->post($mail->confirmUrl)->assertOk();
        Queue::fake();
        $this->stock(2);
        $this->artisan(self::SEND)->assertSuccessful();
        $this->stock(0);
        app()->call([Queue::pushed(SendStockAlert::class)->first(), 'handle']);
        $this->assertNull(StockAlert::sole()->claimed_at);
        $this->stock(1);
        $this->travel(10)->minutes();
        $this->artisan(self::SEND)->assertSuccessful();
        Queue::assertPushed(SendStockAlert::class, 2);
        $this->post($mail->unsubscribeUrl)->assertOk();
        app()->call([Queue::pushed(SendStockAlert::class)->last(), 'handle']);
        Mail::assertSent(StockAlertMail::class, 1);
        $this->assertDatabaseCount('storefront_stock_alerts', 0);
    }

    public function test_expired_request_can_start_again_in_english_before_pruning(): void
    {
        $mail = $this->subscribe();
        $this->travel(8)->days();
        $this->post($mail->confirmUrl)->assertNotFound();
        app()->setLocale('en');
        $this->post(self::ALERT, self::DATA + ['site' => 'english'])->assertSee('Check your inbox');
        $this->assertSame('en', StockAlert::sole()->locale);
        $new = Mail::sent(StockAlertMail::class)->last();
        $this->assertSame('Confirm your stock alert for Music', $new->subject);
        $this->post($new->confirmUrl)->assertOk()->assertSee('Thank you!');
        $this->assertNotNull(StockAlert::sole()->confirmed_at);
    }

    public function test_confirmation_limit_across_products(): void
    {
        foreach (range(1, 4) as $i) {
            Product::create(['handle' => "cd$i", 'name' => 'Music', 'type' => 'physical', 'amount_cent' => 100, 'stock' => 0]);
            $this->post(self::ALERT, ['handle' => "cd$i", 'email' => $i === 4 ? 'buyer@example.org' : self::DATA['email']])->assertOk()->assertSee('Schau in dein Postfach');
        }
        Mail::assertSent(StockAlertMail::class, 3);
        $this->travel(61)->minutes();
        $this->post(self::ALERT, ['handle' => 'cd4'] + self::DATA)->assertOk();
        Mail::assertSent(StockAlertMail::class, 4);
    }

    public function test_brand_limits_products_and_variants(): void
    {
        Product::query()->update(['brand_id' => 1, 'stock' => 0]);
        Product::where('handle', 'shirt')->firstOrFail()->variants()->update(['stock' => 0]);
        $brand = \Mockery::mock();
        $brand->shouldReceive('multiBrandEnabled', 'hasCurrent')->andReturn(true);
        $brand->shouldReceive('currentId')->andReturn(2);
        app()->instance('brand-context', $brand);
        foreach (['cd', 'shirt-m'] as $handle) {
            $this->post(self::ALERT, ['handle' => $handle] + self::DATA)->assertOk();
        }
        Mail::assertNothingSent();
        Product::query()->update(['brand_id' => 2]);
        $this->post(self::ALERT, ['handle' => 'shirt-m'] + self::DATA)->assertOk();
        Mail::assertSent(StockAlertMail::class, 1);
    }

    public function test_sync_failure_is_reported_and_next_recipient_receives_mail(): void
    {
        $this->subscribe();
        $this->post(self::ALERT, ['email' => 'next@example.org'] + self::DATA);
        StockAlert::query()->update(['confirmed_at' => now()]);
        $this->stock(2);
        Exceptions::fake();
        $fake = Mail::getFacadeRoot();
        Mail::swap(\Mockery::mock(Mailer::class));
        Mail::shouldReceive('to')->with('buyer@example.org')->andThrow(new \RuntimeException('rejected'));
        Mail::shouldReceive('to')->with('next@example.org')->andReturn($fake->to('next@example.org'));
        $this->artisan(self::SEND)->assertSuccessful();
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'rejected');
        $this->assertSame('buyer@example.org', StockAlert::sole()->email);
        $fake->assertSent(StockAlertMail::class, 3);
    }

    public function test_resolver_miss_keeps_subscription_until_retired_or_deleted(): void
    {
        $this->subscribe();
        $variant = Product::where('handle', 'shirt')->firstOrFail()->variants()->firstOrFail();
        $variant->update(['stock' => 0]);
        $this->post(self::ALERT, ['handle' => 'shirt-m'] + self::DATA);
        $this->mock(Products::class)->shouldReceive('find')->andReturn(null);
        $this->artisan(self::SEND)->assertSuccessful();
        $this->assertSame(2, StockAlert::count());
        $claim = now()->toDateTimeString();
        StockAlert::query()->update(['confirmed_at' => now(), 'claimed_at' => $claim]);
        $run = fn () => StockAlert::all()->each(fn ($a) => app()->call([new SendStockAlert($a->id, $claim), 'handle']));
        $run();
        $this->assertSame(2, StockAlert::whereNull('claimed_at')->count());
        $variant->update(['retired' => true]);
        Product::where('handle', 'cd')->delete();
        StockAlert::query()->update(['claimed_at' => $claim]);
        $run();
        $this->assertSame(0, StockAlert::count());
    }

    public function test_confirmation_runs_after_response_without_queue(): void
    {
        Bus::fake();
        $this->stock(0);
        $this->post(self::ALERT, self::DATA)->assertOk();
        Mail::assertNothingSent();
        Bus::assertDispatchedAfterResponse(ConfirmStockAlert::class, 1);
        $this->assertFalse(is_subclass_of(ConfirmStockAlert::class, ShouldQueue::class));
    }

    public function test_untrusted_host_and_unknown_site_use_app_url(): void
    {
        config(['app.url' => 'https://trusted.example.org']);
        $this->stock(0);
        $this->from('https://evil.example.org/spam')->post('https://evil.example.org'.self::ALERT, self::DATA + ['site' => 'bad'])->assertOk();
        $mail = Mail::sent(StockAlertMail::class)->first();
        foreach ([$mail->confirmUrl, $mail->unsubscribeUrl] as $link) {
            $this->assertStringStartsWith('https://trusted.example.org/', $link);
        }
        $this->assertNull(StockAlert::sole()->page_url);
        $this->assertSame('default', StockAlert::sole()->site);
        $this->post(str_replace('https://trusted.example.org', 'http://proxy.test', $mail->unsubscribeUrl))->assertOk();
        $this->assertSame(0, StockAlert::count());
    }

    public function test_claim_recovery_and_unsubscribe_respect_delivery_lock(): void
    {
        $mail = $this->subscribe();
        $alert = StockAlert::sole();
        $alert->forceFill(['claimed_at' => now()->subHours(2)])->save();
        $lock = Cache::lock('storefront:stock-alert:'.$alert->id, 120);
        $lock->get(fn () => $this->artisan(self::SEND)->run());
        $this->assertNotNull($alert->refresh()->claimed_at);
        $held = false;
        DB::listen(function ($event) use ($lock, &$held) {
            if (str_starts_with($event->sql, 'delete from "storefront_stock_alerts"')) {
                $held = ! $lock->get();
            }
        });
        $this->post($mail->unsubscribeUrl)->assertOk();
        $this->assertTrue($held);
    }

    public function test_form_site_controls_mail_language_and_worker_links(): void
    {
        Site::setCurrent('english');
        $this->stock(0);
        $form = (string) Antlers::parse('{{ shop:stock_alert_form handle="cd" }}', trusted: true);
        $this->assertStringContainsString('name="site" value="english"', $form);
        Site::setCurrent('default');
        $this->post(self::ALERT, self::DATA + ['site' => 'english'])->assertOk()->assertSee('Check your inbox');
        $this->assertSame('english', StockAlert::sole()->site);
        $mail = Mail::sent(StockAlertMail::class)->first();
        $this->assertSame('Confirm your stock alert for Music', $mail->subject);
        $this->assertStringStartsWith('https://en.example.org/', $mail->confirmUrl);
        $this->post($mail->confirmUrl)->assertOk();
        app()->setLocale('de');
        $this->stock(2);
        $this->artisan(self::SEND)->assertSuccessful();
        $notice = Mail::sent(StockAlertMail::class)->last();
        $this->assertNull($notice->confirmUrl);
        $this->assertStringStartsWith('https://en.example.org/', $notice->unsubscribeUrl);
        $this->assertSame(__('storefront::alerts.available', ['product' => 'Music'], 'en'), $notice->subject);
    }

    public function test_links_ignore_the_path_of_a_site(): void
    {
        Site::setSites(['de' => ['name' => 'De', 'url' => 'https://example.org/de/', 'locale' => 'de_DE']]);
        $this->assertSame('https://example.org', StockAlert::baseUrl('de'));
    }
}
