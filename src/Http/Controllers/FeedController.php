<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicStorefront\Google\GoogleCatalogue;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Statamic\Facades\Site;
use XMLWriter;

class FeedController
{
    public function __invoke(GoogleCatalogue $catalogue): Response
    {
        abort_unless(config('storefront.feed.enabled') && config('storefront.catalogue.collection'), 404);
        $site = Site::current();
        $key = implode(':', ['storefront.feed', $site->handle(), Brands::mode(), Brands::readerId()]);
        $xml = Cache::remember($key, 300, fn () => $this->render($catalogue, $site->absoluteUrl()));

        return response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }

    private function render(GoogleCatalogue $catalogue, string $url): string
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', 'http://base.google.com/ns/1.0');
        $xml->startElement('channel');
        $brand = $catalogue->brand();
        $this->element($xml, 'title', $brand);
        $this->element($xml, 'link', $url);
        $this->element($xml, 'description', $brand);
        foreach ($catalogue->read()['groups'] as $handle => $group) {
            foreach ($group['items'] as $item) {
                $this->writeItem($xml, $brand, $handle, $group, $item);
            }
        }
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function element(XMLWriter $xml, string $name, string $value): void
    {
        $clean = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value, 'UTF-8'));
        $xml->writeElement($name, $clean);
    }

    private function writeItem(XMLWriter $xml, string $brand, string $handle, array $group, array $item): void
    {
        $xml->startElement('item');
        $fields = [
            'id' => $item['sku'], 'title' => mb_substr($item['name'], 0, 150),
            'description' => $group['description'], 'link' => $item['url'] ?? $group['url'], 'image_link' => $group['images'][0],
            'availability' => $item['available'] ? 'in_stock' : 'out_of_stock',
            'price' => $item['price'].' '.$item['currency'], 'condition' => 'new',
            'brand' => $brand, 'identifier_exists' => 'no',
            'item_group_id' => $group['variants'] ? $handle : null,
        ] + $item['axes'];
        foreach (array_filter($fields, filled(...)) as $field => $value) {
            $this->element($xml, 'g:'.$field, $value);
        }
        foreach (array_slice($group['images'], 1, 10) as $image) {
            $this->element($xml, 'g:additional_image_link', $image);
        }
        if ($item['shipping'] !== null) {
            $xml->startElement('g:shipping');
            $this->element($xml, 'g:country', 'DE');
            $this->element($xml, 'g:price', $item['shipping'].' '.$item['currency']);
            $xml->endElement();
        }
        $xml->endElement();
    }
}
