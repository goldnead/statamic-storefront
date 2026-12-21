<?php

namespace Goldnead\StatamicStorefront\Integrations\Insights;

use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Goldnead\StatamicStorefront\Models\Order;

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

    public function value(MetricQuery $query): int
    {
        return $this->available()
            ? Order::forCp()->whereIn('status', ['paid', 'packed'])->count()
            : 0;
    }

    public function series(MetricQuery $query): array
    {
        // Current order status cannot reconstruct historical snapshots.
        return [];
    }
}
