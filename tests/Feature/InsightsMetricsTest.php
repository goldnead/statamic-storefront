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
use Goldnead\StatamicStorefront\Integrations\Insights\ShippingRevenue;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class InsightsMetricsTest extends TestCase
{
    private MetricQuery $query;

    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/insights-contracts.php';
        require_once __DIR__.'/../Fakes/insights-facade.php';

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
        Insights::$root = null;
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

    public function test_provider_registers_three_localized_shop_metrics_and_measures_orders(): void
    {
        $this->sale('paid', '2026-02-28');
        $this->sale('packed', '2026-03-01');
        $this->sale('shipped', '2026-03-02', '2026-03-05');
        $this->sale('cancelled', '2026-03-03');

        $registered = Insights::$root->registered;
        $this->assertSame([
            'shop.open_shipments' => OpenShipments::class,
            'shop.days_to_ship' => DaysToShip::class,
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
            'Tage bis Versand' => [Unit::DURATION, 3.0, ['2026-03-05' => 3.0]],
            'Versandumsatz' => [Unit::CURRENCY, 980, ['2026-03-01' => 490, '2026-03-02' => 490]],
        ], $values);
    }

    public function test_days_use_dispatch_window_and_creation_fallback_and_round_only_the_average(): void
    {
        $metric = new DaysToShip;
        $this->sale('shipped', '2026-03-01', '2026-04-01');
        $this->assertNull($metric->value($this->query));
        $this->sale('shipped', null, '2026-03-01');
        $this->sale('shipped', '2026-02-27', '2026-03-02');
        $this->assertSame(1.8, $metric->value($this->query));
        $this->assertSame(['2026-03' => 1.8], $metric->series(new MetricQuery($this->query->period, MetricQuery::BUCKET_MONTH)));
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
}
