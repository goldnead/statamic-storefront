<?php

namespace Goldnead\StatamicStorefront\Integrations\Insights;

use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;

class ReturnRate extends OrderMetric
{
    public function handle(): string
    {
        return 'shop.return_rate';
    }

    public function label(): string
    {
        return __('storefront::metrics.return_rate');
    }

    public function description(): ?string
    {
        return __('storefront::metrics.return_rate_description');
    }

    public function unit(): string
    {
        return Unit::PERCENT;
    }

    public function available(): bool
    {
        return parent::available() && ShopReturn::available();
    }

    public function value(MetricQuery $query): int|float|null
    {
        return $this->available() ? ($this->rates($query, false)['total'] ?? null) : 0;
    }

    public function series(MetricQuery $query): array
    {
        return $this->available() ? $this->rates($query, true) : [];
    }

    private function rates(MetricQuery $query, bool $bucketed): array
    {
        $rows = Order::forCp()->whereNotNull('shipped_at')
            ->when($query->period->from, fn ($q, $from) => $q->where('shipped_at', '>=', $from))
            ->when($query->period->toExclusive(), fn ($q, $until) => $q->where('shipped_at', '<', $until))
            ->select('shipped_at')
            ->selectSub(ShopReturn::select('id')->whereColumn('order_id', 'shop_orders.id')
                ->where('status', 'received')->limit(1), 'return_id')
            ->toBase()->cursor();

        $length = $query->bucket === MetricQuery::BUCKET_MONTH ? 7 : 10;
        $totals = $returned = $rates = [];
        foreach ($rows as $row) {
            $key = $bucketed ? substr($row->shipped_at, 0, $length) : 'total';
            $totals[$key] = ($totals[$key] ?? 0) + 1;
            $returned[$key] = ($returned[$key] ?? 0) + (int) ($row->return_id !== null);
        }
        foreach ($totals as $key => $count) {
            $rates[$key] = round(100 * $returned[$key] / $count, 1);
        }
        ksort($rates);

        return $rates;
    }
}
