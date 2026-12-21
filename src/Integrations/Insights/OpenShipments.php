<?php

namespace Goldnead\StatamicStorefront\Integrations\Insights;

use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Support\Facades\Schema;

class OpenShipments extends OrderMetric
{
    public function handle(): string
    {
        return 'shop.open_shipments';
    }

    public function label(): string
    {
        return __('storefront::metrics.open_shipments');
    }

    public function description(): ?string
    {
        return __('storefront::metrics.open_shipments_description');
    }

    public function unit(): string
    {
        return Unit::COUNT;
    }

    public function available(): bool
    {
        return parent::available() && Schema::hasTable('shop_order_events');
    }

    public function value(MetricQuery $query): int
    {
        if (! $this->available()) {
            return 0;
        }

        $until = $query->period->toExclusive();

        return Order::forCp()
            ->join('payments', 'payments.id', '=', 'shop_orders.payment_id')
            ->whereNotNull('payments.paid_at')
            ->when($until, fn ($q) => $q->where('payments.paid_at', '<', $until))
            ->where(fn ($q) => $q->whereNull('shipped_at')
                ->when($until, fn ($q) => $q->orWhere('shipped_at', '>=', $until)))
            ->whereNotExists(fn ($q) => $q->from('shop_order_events')
                ->whereColumn('order_id', 'shop_orders.id')
                ->where('to', 'cancelled')
                ->when($until, fn ($q) => $q->where('created_at', '<', $until)))
            ->count();
    }

    public function series(MetricQuery $query): array
    {
        // A single snapshot at the end of the period.
        return [];
    }
}
