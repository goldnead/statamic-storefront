<?php

namespace Goldnead\StatamicStorefront\Fieldtypes;

use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Support\Products;
use Statamic\Fields\Fieldtype;

class ProductHandle extends Fieldtype
{
    protected $component = 'select';

    public static function title(): string
    {
        return __('storefront::messages.product_handle');
    }

    public function preload(): array
    {
        return ['options' => Product::forBrand()->where('active', true)->where('type', Product::TYPE_PHYSICAL)
            ->orderBy('name')->get(['handle', 'name'])
            ->map(fn (Product $product) => ['value' => $product->handle, 'label' => $product->name])->all()];
    }

    public function process($data): ?string
    {
        return is_string($data) && $data !== '' ? $data : null;
    }

    public function augment($value): ?array
    {
        return filled($value) ? app(Products::class)->page($value) : null;
    }
}
