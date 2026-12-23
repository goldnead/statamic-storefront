<?php

namespace Goldnead\StatamicStorefront\Support;

use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Illuminate\Support\Arr;

class Products
{
    public function __construct(private Catalogue $catalogue) {}

    /** @param int $own Units the asking cart reserves itself. */
    public function find(string $handle, Product|ProductVariant|null $model = null, int $own = 0): ?array
    {
        $entry = $this->catalogue->find($handle);
        if (($entry['type'] ?? null) !== Product::TYPE_PHYSICAL || $entry['handle'] !== $handle || array_key_exists('setup_fee', $entry)) {
            return null;
        }

        if (isset($entry['product'])) {
            $model ??= ProductVariant::with('product')->where('sku', $handle)->first();
            if (! $model instanceof ProductVariant || $model->sku !== $handle || ! $model->active || $model->retired
                || $model->product?->handle !== $entry['product']) {
                return null;
            }
            $product = $model->product;
        } else {
            $model ??= Product::where('handle', $handle)->first();
            if (! $model instanceof Product || $model->handle !== $handle) {
                return null;
            }
            $product = $model;
        }
        if (! $product->active || $product->type !== Product::TYPE_PHYSICAL) {
            return null;
        }

        // Products 1.20 exposes a boolean. Resolve the remaining units only for tracked stock.
        $available = $entry['available'] ?? null;
        if (is_bool($available)) {
            $available = $available ? null : 0;
            if ($model->stock !== null && config('statamic-products.manage_stock', true)) {
                $available = max(0, $model->stock - $model->stock_held + $own);
            }
        }

        return [
            'handle' => $handle, 'name' => $entry['name'], 'amount_cent' => $entry['amount_cent'],
            'currency' => $entry['currency'], 'amount' => self::format($entry['amount_cent'], $entry['currency']),
            'price_bound' => $this->catalogue->priceBound($entry),
            'available' => $available, 'sold_out' => $available === 0, 'digital' => $entry['digital'] ?? false, 'gpsr' => $entry['gpsr'] ?? [],
        ];
    }

    public function page(string $handle): ?array
    {
        $product = Product::where('active', true)->where('type', Product::TYPE_PHYSICAL)->where('handle', $handle)->first();
        $variants = [];
        // Parents with variants are deliberately absent from Catalogue::find().
        $models = $product?->variants()->where('retired', false)->orderBy('id')->get();
        if ($product && $models->isNotEmpty()) {
            foreach ($models as $variant) {
                $variant->setRelation('product', $product);
                if ($variant->active && ($item = $this->find($variant->sku, $variant))) {
                    $variants[] = $item + ['sku' => $variant->sku, 'label' => $variant->label($product), 'options' => $variant->options];
                }
            }
            if (! $variants) {
                return null;
            }
            $cheapest = collect($variants)->sortBy('amount_cent')->first();
            $data = Arr::only($cheapest, ['amount', 'amount_cent', 'currency', 'gpsr']);
            $data += ['handle' => $product->handle, 'name' => $product->name, 'sold_out' => collect($variants)->every('sold_out')];
        } else {
            $data = $this->find($handle, $product);
            if (! $data) {
                return null;
            }
        }

        $note = __('storefront::messages.price_note');
        $url = config('storefront.shipping_page_url');

        return $data + ['variants' => $variants, 'price_note' => $url ? '<a href="'.e($url).'">'.e($note).'</a>' : $note];
    }

    public static function format(int $cent, string $currency): string
    {
        $de = str_starts_with(app()->getLocale(), 'de');

        return number_format($cent / 100, 2, $de ? ',' : '.', $de ? '.' : ',').' '.$currency;
    }
}
