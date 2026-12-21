<?php

namespace Goldnead\StatamicStorefront\Integrations\Insights;

use Goldnead\StatamicInsights\Contracts\Metric;
use Goldnead\StatamicInsights\Support\MetricQuery;
use Illuminate\Support\Facades\Schema;

abstract class OrderMetric implements Metric
{
    public function group(): string
    {
        return __('storefront::metrics.group');
    }

    public function available(): bool
    {
        return Schema::hasTable('shop_orders') && Schema::hasTable('payments');
    }

    public function meta(MetricQuery $query): array
    {
        return [];
    }
}
