<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Fieldtypes\ProductHandle;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Antlers;
use Statamic\Facades\User;
use Statamic\Fields\Fieldtype;

class CartTest extends TestCase
{
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection()->getSchemaBuilder()->enableForeignKeyConstraints();
        foreach (['statamic-products', 'statamic-payments'] as $package) {
            $this->loadMigrationsFrom(__DIR__."/../../vendor/goldnead/$package/database/migrations");
        }
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->product = Product::create(['handle' => 'cd', 'type' => 'physical', 'amount_cent' => 1500, 'name' => 'Music', 'stock' => 5, 'stock_held' => 2]);
        $this->withCredentials();
    }

    protected function tearDown(): void
    {
        Catalogue::forgetResolvers();
        parent::tearDown();
    }

    private function start(): string
    {
        $response = $this->postJson('/!/storefront/cart/add', ['handle' => 'cd', 'quantity' => 2])->assertOk()->assertJsonPath('count', 2);
        $token = $response->getCookie('storefront_cart')->getValue();
        $this->assertSame(40, strlen($token));
        $this->withCookie('storefront_cart', $token);

        return $token;
    }

    public function test_stock_checks_total_including_held_units(): void
    {
        $this->start();
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd', 'quantity' => 2])->assertUnprocessable()
            ->assertJsonPath('errors.quantity.0', __('storefront::messages.cart.not_enough_stock', ['available' => 3]));
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertOk()->assertJsonPath('count', 3);
    }

    public function test_cookie_alone_restores_cart_and_login_and_logout_keep_it(): void
    {
        $token = $this->start();
        $this->assertDatabaseHas('storefront_carts', ['token_hash' => hash('sha256', $token), 'user_id' => null]);
        Route::getRoutes()->getByName('statamic.site')->fallback();
        Route::middleware('web')->post('/!/cart-test', fn (Cart $cart) => $cart->view());
        Route::middleware('web')->post('/!/login-test', function () {
            Auth::guard('web')->login(User::make()->id('buyer'));

            return response()->noContent();
        });
        Route::middleware('web')->post('/!/logout-test', function () {
            Auth::guard('web')->logout();

            return response()->noContent();
        });

        Cookie::flushQueuedCookies();
        $this->flushSession();
        $this->postJson('/!/cart-test')->assertOk()->assertJsonPath('count', 2);
        $login = $this->post('/!/login-test')->assertNoContent()->assertCookie('storefront_cart');
        $fresh = $login->getCookie('storefront_cart')->getValue();
        $this->assertNotSame($token, $fresh);
        $this->assertDatabaseHas('storefront_carts', ['user_id' => 'web:buyer', 'token_hash' => hash('sha256', $fresh)]);
        $this->withCookie('storefront_cart', $fresh)->postJson('/!/cart-test')->assertJsonPath('count', 2);
        Cookie::flushQueuedCookies();
        $this->post('/!/logout-test')->assertNoContent()->assertCookieMissing('storefront_cart');
        $this->postJson('/!/cart-test')->assertJsonPath('count', 2);
        $this->withCookie('storefront_cart', $token)->postJson('/!/cart-test')->assertJsonPath('count', 0);
    }

    public function test_login_rotates_guest_token_and_invalidates_old_cookie(): void
    {
        $old = $this->start();
        event(new Login('web', User::make()->id('buyer'), false));
        $this->assertNotSame($old, request()->cookie('storefront_cart'));
        $this->assertDatabaseMissing('storefront_carts', ['token_hash' => hash('sha256', $old)]);
        $this->postJson('/!/storefront/cart/update', ['handle' => 'cd', 'quantity' => 1])->assertJsonValidationErrors('handle');
    }

    public function test_same_id_on_another_guard_cannot_recover_cart(): void
    {
        $this->actingAs(User::make()->id('buyer'), 'web');
        $this->start();
        request()->cookies->remove('storefront_cart');
        event(new Login('staff', User::make()->id('buyer'), false));
        $this->assertSame(0, app(Cart::class)->view()['count']);
        $this->assertDatabaseHas('storefront_carts', ['user_id' => 'web:buyer']);
    }

    public function test_another_guard_cannot_adopt_bound_browser_cart(): void
    {
        $this->start();
        $user = User::make()->id('buyer');
        event(new Login('web', $user, false));
        event(new Login('staff', $user, false));
        $this->assertSame(0, app(Cart::class)->view()['count']);
        $this->assertDatabaseHas('storefront_carts', ['user_id' => 'web:buyer']);
    }

    public function test_offer_resolver_cannot_sell_physical_product_as_offer(): void
    {
        $entry = $this->product->toCatalogueEntry();
        Catalogue::extend(fn ($handle) => in_array($handle, ['offer:aktion', 'offer:aktion:+setup'], true)
            ? ['handle' => $handle, 'product' => 'cd', 'available' => true] + $entry : null);
        foreach (['offer:aktion', 'offer:aktion:+setup'] as $handle) {
            $this->postJson('/!/storefront/cart/add', ['handle' => $handle, 'quantity' => 4])
                ->assertJsonPath('errors.handle.0', __('storefront::messages.cart.invalid'));
        }
        $this->assertDatabaseCount('storefront_cart_lines', 0);
    }

    public function test_setup_fee_is_rejected_even_for_real_handle(): void
    {
        config(['statamic-payments.products.cd' => ['setup_fee' => 500] + $this->product->toCatalogueEntry()]);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertJsonValidationErrors('handle');
        $this->assertDatabaseCount('storefront_cart_lines', 0);
    }

    public function test_second_currency_is_rejected(): void
    {
        $this->start();
        Product::create(['handle' => 'score', 'type' => 'physical', 'amount_cent' => 900, 'name' => 'Score', 'currency' => 'USD']);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'score'])->assertUnprocessable()
            ->assertJsonPath('errors.handle.0', __('storefront::messages.cart.currency_mismatch'));
        $this->assertDatabaseCount('storefront_cart_lines', 1);
    }

    public function test_currency_change_does_not_mix_totals(): void
    {
        $this->start();
        $score = Product::create(['handle' => 'score', 'type' => 'physical', 'amount_cent' => 900, 'name' => 'Score']);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'score'])->assertOk();
        $score->update(['currency' => 'USD']);
        $view = app(Cart::class)->view();
        $this->assertSame(['score'], $view['unavailable']);
        $this->assertSame(3000, $view['total_amount_cent']);
    }

    public function test_add_requires_csrf_token(): void
    {
        $this->app['env'] = 'local';
        $this->post('/!/storefront/cart/add', ['handle' => 'cd'])->assertStatus(419);
        $this->assertDatabaseCount('storefront_carts', 0);
    }

    public function test_login_recovers_latest_live_cart_without_merging(): void
    {
        foreach ([-3, -2, -1] as $offset) {
            DB::table('storefront_carts')->insert(['user_id' => 'web:buyer', 'token_hash' => hash('sha256', (string) $offset),
                'expires_at' => now()->addDays($offset === -1 ? -1 : 1), 'updated_at' => now()->addHours($offset)]);
        }
        event(new Login('web', User::make()->id('buyer'), false));
        $this->assertDatabaseHas('storefront_carts', ['id' => 2, 'token_hash' => hash('sha256', request()->cookie('storefront_cart'))]);
        $this->assertDatabaseCount('storefront_carts', 3);
    }

    public function test_price_and_name_are_live_and_inactive_lines_are_retained(): void
    {
        $this->start();
        $this->product->update(['amount_cent' => 1900, 'name' => 'Live']);
        $this->assertSame('Live 3800 2', (string) Antlers::parse('{{ shop:cart }}{{ lines }}{{ name }} {{ line_amount_cent }}{{ /lines }}{{ /shop:cart }} {{ shop:cart_count }}', trusted: true));
        $this->product->update(['active' => false]);
        $view = app(Cart::class)->view();
        $this->assertSame(['cd'], $view['unavailable']);
        $this->assertSame([], $view['lines']);
        $this->assertSame(0, $view['total_amount_cent']);
        $this->assertDatabaseHas('storefront_cart_lines', ['handle' => 'cd', 'quantity' => 2]);
        $this->postJson('/!/storefront/cart/remove', ['handle' => 'cd'])->assertOk()->assertJsonPath('unavailable', []);
    }

    public function test_unknown_and_digital_products_are_rejected(): void
    {
        $this->product->update(['type' => 'download', 'digital' => true]);
        foreach (['missing', 'cd'] as $handle) {
            $this->postJson('/!/storefront/cart/add', compact('handle'))->assertJsonValidationErrors('handle');
        }
        $this->assertDatabaseCount('storefront_carts', 0);
    }

    public function test_limit_unlimited_stock_expiry_refresh_and_zero_removal(): void
    {
        config(['storefront.cart.max_quantity' => 4, 'storefront.cart.lifetime_days' => 3]);
        $this->product->update(['stock' => null]);
        $this->start();
        $this->travel(1)->day();
        $this->freezeTime();
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd', 'quantity' => 3])->assertJsonValidationErrors('quantity');
        $this->postJson('/!/storefront/cart/update', ['handle' => 'cd', 'quantity' => 4])->assertOk()->assertJsonPath('count', 4)->assertCookie('storefront_cart');
        $this->assertDatabaseHas('storefront_carts', ['expires_at' => now()->addDays(3)->toDateTimeString()]);
        $this->postJson('/!/storefront/cart/update', ['handle' => 'cd', 'quantity' => 0])->assertOk()->assertJsonPath('count', 0);
        $this->assertDatabaseCount('storefront_cart_lines', 0);
    }

    public function test_prune_only_deletes_expired_carts_and_their_lines(): void
    {
        $this->start();
        $this->travel(31)->days();
        $this->start();
        $this->artisan('storefront:prune-carts')->assertSuccessful();
        $this->assertDatabaseCount('storefront_carts', 1);
        $this->assertDatabaseCount('storefront_cart_lines', 1);
        $this->assertDatabaseHas('storefront_cart_lines', ['cart_id' => 2]);
    }

    public function test_product_gpsr_price_note_variants_and_add_form(): void
    {
        app()->setLocale('de');
        config(['storefront.shipping_page_url' => '/versand']);
        $this->product->update(['gpsr_manufacturer' => 'Studio', 'gpsr_address' => 'Berlin', 'gpsr_email' => 'info@example.org']);
        foreach (['s' => 0, 'm' => 2] as $size => $stock) {
            $this->product->variants()->create(['sku' => 'cd-'.$size, 'options' => ['size' => $size], 'stock' => $stock]);
        }
        $html = (string) Antlers::parse('{{ shop:product handle="cd" }}{{ gpsr:manufacturer }} {{ gpsr:address }} {{ gpsr:email }} {{ price_note }} {{ variants }}{{ if sold_out }}{{ sku }}!{{ /if }}{{ /variants }}{{ /shop:product }}', trusted: true);
        $this->assertStringContainsString('Studio Berlin info@example.org', $html);
        $this->assertStringContainsString('<a href="/versand">inkl. MwSt., zzgl. Versandkosten</a>', $html);
        $this->assertStringContainsString('cd-s!', $html);
        $this->assertStringNotContainsString('cd-m!', $html);
        $form = (string) Antlers::parse('{{ shop:add_form handle="cd" }}', trusted: true);
        $this->assertStringContainsString('value="cd-s" disabled', $form);
        $this->assertStringContainsString('value="cd-m">', $form);
        $this->assertStringContainsString('name="_token"', $form);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd'])->assertJsonValidationErrors('handle');
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd-s'])->assertJsonValidationErrors('quantity');
        $this->postJson('/!/storefront/cart/add', ['handle' => 'cd-m'])->assertOk()->assertJsonPath('lines.0.available', 2);
    }

    public function test_fieldtype_preloads_active_physical_handles_and_augments_product(): void
    {
        Product::create(['handle' => 'other', 'type' => 'physical', 'active' => false, 'amount_cent' => 0, 'name' => 'Other']);
        Product::create(['handle' => 'file', 'type' => 'download', 'digital' => true, 'amount_cent' => 0, 'name' => 'File']);
        $field = new ProductHandle;
        $this->assertSame(ProductHandle::class, app('statamic.extensions')[Fieldtype::class]['product_handle']);
        $this->assertSame('select', $field->component());
        $this->assertSame([['value' => 'cd', 'label' => 'Music']], $field->preload()['options']);
        $this->assertSame('cd', $field->process('cd'));
        $this->assertSame('incl. VAT, plus shipping', $field->augment('cd')['price_note']);
    }

    public function test_forms_and_browser_redirect(): void
    {
        foreach (['add', 'update', 'remove'] as $action) {
            $html = (string) Antlers::parse('{{ shop:'.$action.'_form handle="cd" }}<button>Go</button>{{ /shop:'.$action.'_form }}', trusted: true);
            $this->assertStringContainsString('/!/storefront/cart/'.$action, $html);
            $this->assertStringContainsString('<button>Go</button>', $html);
        }
        $this->from('/shop')->post('/!/storefront/cart/add', ['handle' => 'cd'])->assertRedirect('/shop')->assertSessionHas('success');
    }

    public function test_multiple_lines_have_independent_prices_counts_and_stock(): void
    {
        $this->start();
        Product::create(['handle' => 'score', 'type' => 'physical', 'amount_cent' => 900, 'name' => 'Sheet music']);
        $this->postJson('/!/storefront/cart/add', ['handle' => 'score', 'amount_cent' => 1])
            ->assertOk()->assertJsonPath('count', 3)->assertJsonPath('total_amount_cent', 3900)
            ->assertJsonPath('lines.0.unit_amount', '15.00 EUR')->assertJsonPath('lines.1.line_amount', '9.00 EUR')
            ->assertJsonPath('lines.1.available', null);
        $this->product->update(['stock' => 2]);
        $this->postJson('/!/storefront/cart/update', ['handle' => 'score', 'quantity' => 2])
            ->assertOk()->assertJsonPath('total_amount_cent', 1800)->assertJsonPath('unavailable', ['cd']);
        $this->assertDatabaseCount('storefront_cart_lines', 2);
    }

    public function test_browser_cart_wins_over_existing_user_cart(): void
    {
        $this->start();
        DB::table('storefront_carts')->insert(['user_id' => 'web:buyer', 'token_hash' => hash('sha256', 'old'), 'expires_at' => now()->addDay()]);
        event(new Login('web', User::make()->id('buyer'), false));
        $this->assertDatabaseHas('storefront_carts', ['id' => 1, 'user_id' => 'web:buyer', 'token_hash' => hash('sha256', request()->cookie('storefront_cart'))]);
        $this->assertDatabaseHas('storefront_carts', ['user_id' => 'web:buyer', 'token_hash' => hash('sha256', 'old')]);
        $this->assertSame(2, app(Cart::class)->view()['count']);
    }

    public function test_daily_schedule_and_action_middleware(): void
    {
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'storefront:prune-carts') && $event->expression === '0 0 * * *'));
        foreach (['add', 'update', 'remove'] as $action) {
            $route = app('router')->getRoutes()->getByName('statamic.storefront.cart.'.$action);
            $this->assertSame(['POST'], $route->methods());
            $this->assertContains('throttle:30,1', $route->gatherMiddleware());
            $this->assertContains('web', $route->gatherMiddleware());
        }
    }

    public function test_readme_templates_render_dynamic_handles_and_unavailable_items(): void
    {
        $this->start();
        Product::create(['handle' => 'shirt', 'type' => 'physical', 'amount_cent' => 2200, 'name' => 'Tee']);
        $readme = file_get_contents(__DIR__.'/../../README.md');
        preg_match_all('/```antlers\n(.*?)```/s', $readme, $templates);
        $cartTemplate = collect($templates[1])->first(fn ($template) => str_contains($template, '{{ shop:cart }}'));
        $page = (string) Antlers::parse($templates[1][0], trusted: true);
        $this->assertStringContainsString('name="handle" value="shirt"', $page);
        $cart = (string) Antlers::parse($cartTemplate, trusted: true);
        $this->assertSame(3, substr_count($cart, 'name="handle" value="cd"'));
        $this->assertStringContainsString('value="2"', $cart);
        $this->product->update(['active' => false]);
        $this->assertStringContainsString('Unavailable: cd', (string) Antlers::parse($cartTemplate, trusted: true));
    }
}
