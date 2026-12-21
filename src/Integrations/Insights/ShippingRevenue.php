<?php

namespace Goldnead\StatamicStorefront\Integrations\Insights;

use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Goldnead\StatamicPayments\Integrations\Insights\PaymentMetric;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ShippingRevenue extends PaymentMetric
{
    public function handle(): string
    {
        return 'shop.shipping_revenue';
    }

    public function label(): string
    {
        return __('storefront::metrics.shipping_revenue');
    }

    public function description(): ?string
    {
        return __('storefront::metrics.shipping_revenue_description');
    }

    public function unit(): string
    {
        return Unit::CURRENCY;
    }

    public function group(): string
    {
        return __('storefront::metrics.group');
    }

    public function available(): bool
    {
        return Schema::hasTable('shop_orders') && parent::available() && Schema::hasTable('payment_items');
    }

    public function meta(MetricQuery $query): array
    {
        return ['currency' => $this->currencyOf($query)];
    }

    public function value(MetricQuery $query): int
    {
        return $this->available() ? (int) $this->shippingLines($query)->sum('payment_items.amount_cent') : 0;
    }

    public function series(MetricQuery $query): array
    {
        if (! $this->available()) {
            return [];
        }

        return array_map('intval', $this->bucketed($this->shippingLines($query), $query, 'sum(payment_items.amount_cent)'));
    }

    public function filterOptions(): array
    {
        if (! $this->available()) {
            return ['currency' => []];
        }

        $options = DB::table('payments')
            ->whereIn('id', $this->orderPaymentIds())
            ->where('status', 'paid')
            ->whereNotNull('currency')
            ->groupBy('currency')
            ->orderByRaw('count(*) desc')
            ->pluck('currency')
            ->map(fn ($currency) => ['value' => $currency, 'label' => $currency])
            ->all();

        return ['currency' => $options];
    }

    private function orderPaymentIds(): Builder
    {
        return Order::forCp()->where('status', '!=', 'cancelled')->select('payment_id')->toBase();
    }

    private function shippingLines(MetricQuery $query): Builder
    {
        return $this->paidInPeriod($query)
            ->whereIn('payments.id', $this->orderPaymentIds())
            ->join('payment_items', 'payment_items.payment_id', '=', 'payments.id')
            ->where('payment_items.kind', PaymentItem::KIND_SHIPPING);
    }
}
