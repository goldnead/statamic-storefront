<?php

namespace Goldnead\StatamicStorefront\Google;

use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Statamic\Facades\Site;

class GoogleCatalogue
{
    public function __construct(private ProductPages $pages, private Catalogue $catalogue, private ShippingRates $rates) {}

    public function brand(): string
    {
        return config('storefront.catalogue.brand') ?: config('storefront.shop_name') ?: Site::current()->name();
    }

    public function read(?string $handle = null, bool $checkImages = false): array
    {
        $pages = $this->pages->resolve($handle, $checkImages);
        if ($handle !== null && ! isset($pages[$handle])) {
            return ['groups' => [], 'issues' => []];
        }

        $query = Product::forBrand()->where('active', true)
            ->with(['variants' => fn ($q) => $q->where('retired', false)->orderBy('id')]);
        if ($handle === null) {
            $query->where('type', Product::TYPE_PHYSICAL);
        } else {
            $query->where('handle', $handle);
        }

        $products = $query->get();
        $configured = $this->catalogue->configured();
        $standard = collect($this->rates->methods('DE'))->where('handle', 'standard')->where('pickup', false);
        $rate = $standard->count() === 1 ? $standard->first() : null;
        $groups = $issues = [];
        foreach ($products as $product) {
            $key = $product->handle;
            if (! isset($pages[$key])) {
                $issues[$key] = 'page';

                continue;
            }
            if ($checkImages && $pages[$key]['missing']) {
                $issues[$key] = 'file';

                continue;
            }
            if ($handle === null && ! $pages[$key]['images']) {
                $issues[$key] = 'image';

                continue;
            }

            $variants = $product->variants->isNotEmpty();
            $items = [];
            if ($product->type === Product::TYPE_DOWNLOAD) {
                // Products only sets the catalogue type explicitly for physical goods.
                $entry = $this->catalogue->find($key);
                if ($entry && ! isset($configured[$key])) {
                    $items[] = $this->item($entry, null);
                }
            } elseif ($product->type === Product::TYPE_PHYSICAL) {
                $models = $variants ? $product->variants->where('active', true) : [$product];
                foreach ($models as $model) {
                    if ($model instanceof ProductVariant) {
                        $model->setRelation('product', $product);
                    }
                    $entry = $model->toCatalogueEntry();
                    if (isset($configured[$entry['handle']])) {
                        $issues[$entry['handle']] = 'collision';

                        continue;
                    }
                    $item = $this->item($entry, $rate, $variants ? $model->options : []);
                    if ($variants) {
                        $item['url'] = ProductPages::variantUrl($pages[$key]['url'], $item['sku']);
                    }
                    $items[] = $item;
                }
            }
            if ($items) {
                $groups[$key] = $pages[$key] + compact('items', 'variants') + ['name' => $product->name];
            } else {
                $issues[$key] ??= 'inactive';
            }
        }

        if ($handle !== null && isset($pages[$handle], $configured[$handle])) {
            $entry = $this->catalogue->find($handle);
            $reader = Brands::readerId();
            $visible = Brands::mode() === Brands::SINGLE || ($reader !== null && $reader === ($entry['brand_id'] ?? null));
            if ($visible && ($entry['type'] ?? null) === Product::TYPE_DOWNLOAD) {
                $groups[$handle] = $pages[$handle] + ['name' => $entry['name'], 'variants' => false, 'items' => [$this->item($entry, null)]];
            }
        }

        return compact('groups', 'issues');
    }

    private function item(array $entry, ?array $rate, array $options = []): array
    {
        $axes = [];
        foreach ($options as $name => $value) {
            $axis = match (mb_strtolower(trim($name))) {
                'größe', 'grösse', 'groesse', 'size' => 'size',
                'farbe', 'color', 'colour' => 'color',
                default => null,
            };
            if ($axis && filled($value)) {
                $axes[$axis] = $value;
            }
        }

        $amount = $entry['amount_cent'];
        $shipping = $rate['amount_cent'] ?? null;
        if ($shipping !== null && $rate['free_from_cent'] !== null && $amount >= $rate['free_from_cent']) {
            $shipping = 0;
        }

        return [
            'sku' => $entry['handle'], 'name' => $entry['name'], 'axes' => $axes,
            'price' => number_format($amount / 100, 2, '.', ''), 'currency' => $entry['currency'],
            'available' => ($entry['type'] ?? null) !== Product::TYPE_PHYSICAL || $entry['available'],
            'shipping' => $shipping === null ? null : number_format($shipping / 100, 2, '.', ''),
        ];
    }
}
