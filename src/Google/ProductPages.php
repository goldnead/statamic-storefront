<?php

namespace Goldnead\StatamicStorefront\Google;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;

class ProductPages
{
    public function resolve(?string $handle = null): array
    {
        $config = config('storefront.catalogue');
        if (empty($config['collection'])) {
            return [];
        }

        $collection = Collection::findByHandle($config['collection']);
        if (! $collection) {
            return [];
        }
        $query = $collection->queryEntries()->where('site', Site::current()->handle());
        if ($handle !== null) {
            $query->where($config['product_field'], $handle);
        }

        $pages = [];
        foreach ($query->get() as $entry) {
            $key = $entry->value($config['product_field']);
            if (! is_string($key) || $entry->status() !== 'published' || ! $entry->url()) {
                continue;
            }

            $description = $entry->value($config['description_field']);
            if (! is_string($description)) {
                $description = '';
            }
            $plain = html_entity_decode(strip_tags(preg_replace('/<(?:br\b[^>]*|\/p|\/li)>/i', ' ', $description)), ENT_QUOTES | ENT_HTML5);
            $pages[$key] = [
                'url' => $entry->absoluteUrl(),
                'description' => mb_substr(trim(preg_replace('/\s+/u', ' ', $plain)), 0, 5000),
                'images' => $this->images($entry, $config),
            ];
        }

        return $pages;
    }

    private function images($entry, array $config): array
    {
        $field = $config['images_field'];
        $fields = $entry->blueprint()->fields();
        $assets = $fields->has($field) && $fields->get($field)->type() === 'assets';
        $container = $assets ? $fields->get($field)->get('container') : null;
        $urls = [];
        foreach (Arr::wrap($entry->value($field)) as $path) {
            if ($path instanceof Asset) {
                $url = $path->absoluteUrl();
            } elseif (! is_string($path) || blank($path)) {
                continue;
            } elseif ($assets || str_contains($path, '::')) {
                // Resolve paths without executing an augmented asset query per entry.
                [$id, $path] = str_contains($path, '::') ? explode('::', $path, 2) : [$container, $path];
                if (! $id && AssetContainer::all()->count() !== 1) {
                    continue;
                }
                $disk = $id ? AssetContainer::find($id) : AssetContainer::all()->first();
                $url = $disk?->makeAsset($path)->absoluteUrl();
            } else {
                $url = preg_match('~^https?://~i', $path) ? $path : Storage::disk($config['images_disk'])->url($path);
            }
            if ($url) {
                $urls[] = url($url);
            }
        }

        return array_values(array_unique($urls));
    }
}
