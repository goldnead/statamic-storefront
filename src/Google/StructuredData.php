<?php

namespace Goldnead\StatamicStorefront\Google;

class StructuredData
{
    private const SCHEMA = 'https://schema.org/';

    public function __construct(private GoogleCatalogue $catalogue) {}

    public function script(string $handle, bool $preorder): string
    {
        $group = $this->catalogue->read($handle)['groups'][$handle] ?? null;
        if (! $group) {
            return '';
        }

        $data = array_filter([
            '@context' => self::SCHEMA,
            'url' => $group['url'],
            'description' => $group['description'],
            'brand' => ['@type' => 'Brand', 'name' => $this->catalogue->brand()],
        ], filled(...));
        $axes = $products = [];
        foreach ($group['items'] as $item) {
            $products[] = array_filter([
                '@type' => 'Product', 'sku' => $item['sku'], 'name' => $item['name'],
                'image' => $group['images'], 'offers' => $this->offer($item, $item['url'] ?? $group['url'], $preorder),
            ], filled(...)) + $item['axes'];
            $axes += $item['axes'];
        }

        if ($group['variants']) {
            $data += ['@type' => 'ProductGroup', 'name' => $group['name'], 'productGroupID' => $handle, 'hasVariant' => $products];
            if ($axes) {
                $data['variesBy'] = array_map(fn ($axis) => self::SCHEMA.$axis, array_keys($axes));
            }
        } else {
            $data += $products[0];
        }

        return '<script type="application/ld+json">'.json_encode($data, JSON_HEX_TAG | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).'</script>';
    }

    private function offer(array $item, string $url, bool $preorder): array
    {
        $offer = [
            '@type' => 'Offer', 'url' => $url, 'price' => $item['price'], 'priceCurrency' => $item['currency'],
            'availability' => self::SCHEMA.($preorder ? 'PreOrder' : ($item['available'] ? 'InStock' : 'OutOfStock')),
            'itemCondition' => self::SCHEMA.'NewCondition',
        ];
        if ($item['shipping'] !== null) {
            $offer['shippingDetails'] = [
                '@type' => 'OfferShippingDetails',
                'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'DE'],
                'shippingRate' => ['@type' => 'MonetaryAmount', 'currency' => $item['currency'], 'value' => $item['shipping']],
            ];
        }

        return $offer;
    }
}
