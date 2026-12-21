<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicInsights\Contracts\Metric;
use Goldnead\StatamicInsights\Facades\Insights;
use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Period;
use Goldnead\StatamicInsights\Support\Unit;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicStorefront\Integrations\Insights\DaysToShip;
use Goldnead\StatamicStorefront\Integrations\Insights\OpenShipments;
use Goldnead\StatamicStorefront\Integrations\Insights\ReturnRate;
use Goldnead\StatamicStorefront\Integrations\Insights\ShippingRevenue;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class InsightsMetricsTest extends TestCase
{
    private static bool $usingFake = false;

    private MetricQuery $query;

    protected function setUp(): void
    {
        if (! self::$usingFake) {
            if (class_exists(Insights::class) || interface_exists(Metric::class)) {
                parent::setUp();
                $this->markTestSkipped('These registration tests require the Insights fake and cannot replace an installed package.');
            }

            require_once __DIR__.'/../Fakes/insights-contracts.php';
            require_once __DIR__.'/../Fakes/insights-facade.php';
            self::$usingFake = true;
        }

        Insights::$root = new class
        {
            public array $registered = [];

            public function registerMetric(string $metric, string $handle): void
            {
                if (str_starts_with($handle, 'shop.')) {
                    $this->registered[$handle] = $metric;
                }
            }
        };

        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-payments/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->query = new MetricQuery(Period::between(Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay()));
    }

    protected function tearDown(): void
    {
        if (self::$usingFake) {
            Insights::$root = null;
        }

        parent::tearDown();
    }

    private function sale(?string $status, ?string $paid, ?string $shipped = null, string $currency = 'EUR'): Payment
    {
        $payment = Payment::create([
            'provider' => 'fake', 'provider_id' => uniqid('tr_'), 'product' => 'cd',
            'amount_cent' => 1990, 'currency' => $currency, 'status' => Payment::STATUS_PAID,
            'email' => 'buyer@example.org', 'name' => 'Eva Muster', 'paid_at' => $paid,
        ]);
        $payment->items()->createMany([
            ['product' => 'cd', 'name' => 'CD', 'amount_cent' => 1500],
            ['product' => 'shipping', 'name' => 'Standard', 'amount_cent' => 490, 'kind' => PaymentItem::KIND_SHIPPING],
        ]);
        if ($status !== null) {
            Order::forceCreate([
                'payment_id' => $payment->id, 'status' => $status,
                'created_at' => '2026-02-28 12:00:00', 'shipped_at' => $shipped,
            ]);
        }

        return $payment;
    }

    private function cancelSale(string $paid, string $cancelled): void
    {
        $payment = $this->sale('paid', $paid);
        $this->travelTo(Carbon::parse($cancelled), function () use ($payment) {
            Order::where('payment_id', $payment->id)->firstOrFail()->transition('cancelled');
        });
    }

    public function test_open_shipments_use_payment_dispatch_and_cancellation_times_at_each_period_end(): void
    {
        $previous = new MetricQuery(Period::between(Carbon::parse('2026-01-29'), Carbon::parse('2026-02-28')->endOfDay()));
        $metric = new OpenShipments;
        $this->sale('shipped', '2026-02-28 23:59:59', '2026-03-01 00:00:00');
        $this->cancelSale('2026-02-28', '2026-03-01 00:00:00');
        $this->cancelSale('2026-02-28', '2026-02-28 23:59:59');
        $this->sale('paid', null);
        $this->sale('packed', '2026-03-01 00:00:00');

        $this->assertSame(2, $metric->value($previous));
        $this->assertSame(1, $metric->value($this->query));
    }

    private function selectBrand(?int $id): void
    {
        $manager = \Mockery::mock();
        $manager->allows()->multiBrandEnabled()->andReturn(true);
        $manager->allows()->scopeIsDisabled()->andReturn(false);
        $manager->allows()->failMode()->andReturn('open');
        $manager->allows()->hasCurrent()->andReturn($id !== null);
        $manager->allows()->currentId()->andReturn($id);
        $this->app->instance('brand-context', $manager);
    }

    public function test_revenue_and_currency_options_only_include_the_selected_brands_orders(): void
    {
        $this->sale('paid', '2026-03-01')->update(['brand_id' => 1]);
        $this->sale('paid', '2026-03-02')->update(['brand_id' => 2]);
        $this->sale('paid', '2026-03-02', currency: 'CHF')->update(['brand_id' => 2]);
        $this->sale(null, '2026-03-02', currency: 'USD')->update(['brand_id' => 1]);
        $this->selectBrand(1);

        $metric = new ShippingRevenue;
        $this->assertSame(490, $metric->value($this->query));
        $this->assertSame(['2026-03-01' => 490], $metric->series($this->query));
        $this->assertSame(0, $metric->value($this->query->with('currency', 'CHF')));
        $this->assertSame(['EUR'], array_column($metric->filterOptions()['currency'], 'value'));
    }

    public function test_unresolved_brand_in_open_mode_hides_revenue_and_currencies(): void
    {
        $this->sale('paid', '2026-03-01')->update(['brand_id' => 2]);
        $this->selectBrand(null);

        $metric = new ShippingRevenue;
        $this->assertSame(0, $metric->value($this->query));
        $this->assertSame([], $metric->series($this->query));
        $this->assertSame(['currency' => []], $metric->filterOptions());
    }

    public function test_provider_registers_four_localized_shop_metrics_and_measures_orders(): void
    {
        $this->sale('paid', '2026-02-28');
        $this->sale('packed', '2026-03-01');
        $this->sale('shipped', '2026-03-02', '2026-03-05');
        $this->cancelSale('2026-03-03', '2026-03-04');

        $registered = Insights::$root->registered;
        $this->assertSame([
            'shop.open_shipments' => OpenShipments::class,
            'shop.days_to_ship' => DaysToShip::class,
            'shop.return_rate' => ReturnRate::class,
            'shop.shipping_revenue' => ShippingRevenue::class,
        ], $registered);

        foreach ($registered as $handle => $class) {
            $metric = new $class;
            $this->assertInstanceOf(Metric::class, $metric);
            $this->assertSame($handle, $metric->handle());
            $this->assertTrue($metric->available());
            foreach (['en', 'de'] as $locale) {
                app()->setLocale($locale);
                $this->assertSame('Shop', $metric->group());
                $this->assertStringNotContainsString('::', $metric->label());
                $this->assertStringNotContainsString('::', $metric->description());
            }
            $values[$metric->label()] = [$metric->unit(), $metric->value($this->query), $metric->series($this->query)];
        }
        $this->assertSame([
            'Offene Sendungen' => [Unit::COUNT, 2, []],
            'Tage bis Versand' => [Unit::DURATION, 259200, ['2026-03-05' => 259200]],
            'Retourenquote' => [Unit::PERCENT, 0.0, ['2026-03-05' => 0.0]],
            'Versandumsatz' => [Unit::CURRENCY, 980, ['2026-03-01' => 490, '2026-03-02' => 490]],
        ], $values);
    }

    public function test_days_use_dispatch_window_and_creation_fallback_and_round_only_the_average(): void
    {
        $metric = new DaysToShip;
        $this->sale('shipped', '2026-03-01', '2026-04-01');
        $this->assertNull($metric->value($this->query));
        $this->sale('shipped', null, '2026-03-01');
        $this->sale('shipped', '2026-02-27', '2026-03-02 00:00:01');
        $this->assertSame(151201, $metric->value($this->query));
        $this->assertSame(['2026-03' => 151201], $metric->series(new MetricQuery($this->query->period, MetricQuery::BUCKET_MONTH)));
    }

    public function test_revenue_requires_paid_shop_orders_and_separates_currencies(): void
    {
        config(['statamic-payments.currency' => 'CHF']);
        $metric = new ShippingRevenue;
        $this->sale(null, '2026-03-01');
        $this->sale('paid', '2026-03-01')->update(['status' => 'open']);
        $this->sale('paid', '2026-04-01');
        $this->assertSame(0, $metric->value($this->query->with('currency', 'EUR')));
        $this->sale('paid', '2026-03-31 23:59:59', currency: 'CHF');
        $this->sale('packed', '2026-03-02');
        $this->sale('paid', '2026-03-02');
        $this->assertSame(['currency' => 'CHF'], $metric->meta($this->query));
        $this->assertSame(490, $metric->value($this->query));
        $this->assertSame(980, $metric->value($this->query->with('currency', 'EUR')));
        $this->assertSame(['EUR', 'CHF'], array_column($metric->filterOptions()['currency'], 'value'));
    }

    public function test_missing_orders_table_returns_zero_and_empty_series(): void
    {
        Schema::drop('shop_orders');
        foreach (Insights::$root->registered as $class) {
            $metric = new $class;
            $this->assertFalse($metric->available());
            $this->assertSame(0, $metric->value($this->query));
            $this->assertSame([], $metric->series($this->query));
        }
    }

    public function test_return_rate_counts_each_shipment_once_by_brand_and_shipping_date(): void
    {
        $metric = new ReturnRate;
        $this->assertNull($metric->value($this->query));
        foreach ([[1, '2026-03-01', 2], [1, '2026-03-02', 0], [1, '2026-04-01', 1], [2, '2026-03-01', 1]] as [$brand, $date, $count]) {
            $payment = $this->sale($count ? 'returned' : 'shipped', '2026-02-25', $date);
            $payment->update(['brand_id' => $brand]);
            $id = Order::where('payment_id', $payment->id)->value('id');
            ShopReturn::create(['order_id' => $id, 'status' => 'announced']);
            for ($i = 0; $i < $count; $i++) {
                ShopReturn::create(['order_id' => $id, 'status' => 'received', 'received_at' => '2026-05-01']);
            }
        }
        $this->selectBrand(1);
        $this->assertSame(50.0, $metric->value($this->query));
        $this->assertSame(['2026-03-01' => 100.0, '2026-03-02' => 0.0], $metric->series($this->query));
        $this->assertSame(['2026-03' => 50.0], $metric->series(new MetricQuery($this->query->period, MetricQuery::BUCKET_MONTH)));
        $this->selectBrand(2);
        $this->assertSame(100.0, $metric->value($this->query));
        Schema::drop('shop_return_lines');
        $this->assertFalse($metric->available());
    }
}
