<?php

namespace Goldnead\StatamicStorefront\Integrations\Insights;

use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Support\Carbon;

class DaysToShip extends OrderMetric
{
    public function handle(): string
    {
        return 'shop.days_to_ship';
    }

    public function label(): string
    {
        return __('storefront::metrics.days_to_ship');
    }

    public function description(): ?string
    {
        return __('storefront::metrics.days_to_ship_description');
    }

    public function unit(): string
    {
        return Unit::DURATION;
    }

    public function value(MetricQuery $query): int|float|null
    {
        if (! $this->available()) {
            return 0;
        }

        return $this->averages($query, false)['total'] ?? null;
    }

    public function series(MetricQuery $query): array
    {
        return $this->available() ? $this->averages($query, true) : [];
    }

    /** @return array<string, float> */
    private function averages(MetricQuery $query, bool $bucketed): array
    {
        $period = $query->period;
        $rows = Order::forCp()
            ->join('payments', 'payments.id', '=', 'shop_orders.payment_id')
            ->where('shop_orders.status', 'shipped')
            ->whereNotNull('shipped_at')
            ->when($period->from, fn ($q, $from) => $q->where('shipped_at', '>=', $from))
            ->when($period->toExclusive(), fn ($q, $until) => $q->where('shipped_at', '<', $until))
            ->toBase()
            ->select(['shipped_at', 'payments.paid_at', 'shop_orders.created_at'])
            ->cursor();

        // Stream timestamps to keep fractional days portable across SQL drivers.
        $format = $query->bucket === MetricQuery::BUCKET_MONTH ? 'Y-m' : 'Y-m-d';
        $seconds = $counts = [];
        foreach ($rows as $row) {
            $start = $row->paid_at ?? $row->created_at;
            if ($start === null) {
                continue;
            }

            $shipped = Carbon::parse($row->shipped_at);
            $key = $bucketed ? $shipped->format($format) : 'total';
            $seconds[$key] = ($seconds[$key] ?? 0) + ($shipped->timestamp - Carbon::parse($start)->timestamp);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $averages = [];
        foreach ($seconds as $key => $sum) {
            $averages[$key] = round($sum / $counts[$key] / 86400, 1);
        }

        ksort($averages);

        return $averages;
    }
}
