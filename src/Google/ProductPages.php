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
    public static function variantUrl(string $url, string $sku): string
    {
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);

        return $base.(str_contains($base, '?') ? '&' : '?').'variant='.rawurlencode($sku)
            .($fragment === null ? '' : '#'.$fragment);
    }

    public function resolve(?string $handle = null, bool $checkImages = false): array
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
            [$images, $missing] = $this->images($entry, $config, $checkImages);
            $pages[$key] = [
                'url' => $entry->absoluteUrl(),
                'description' => mb_substr(trim(preg_replace('/\s+/u', ' ', mb_scrub($plain, 'UTF-8'))), 0, 5000),
                'images' => $images, 'missing' => $missing,
            ];
        }

        return $pages;
    }

    private function images($entry, array $config, bool $checkImages): array
    {
        $field = $config['images_field'];
        $fields = $entry->blueprint()->fields();
        $assets = $fields->has($field) && $fields->get($field)->type() === 'assets';
        $container = $assets ? $fields->get($field)->get('container') : null;
        $urls = [];
        $missing = false;
        foreach (Arr::wrap($entry->value($field)) as $path) {
            if ($path instanceof Asset) {
                $asset = $path;
            } elseif (! is_string($path) || blank($path)) {
                continue;
            } elseif ($assets || str_contains($path, '::')) {
                // Resolve paths without executing an augmented asset query per entry.
                [$id, $path] = str_contains($path, '::') ? explode('::', $path, 2) : [$container, $path];
                if (! $id && AssetContainer::all()->count() !== 1) {
                    $missing = true;

                    continue;
                }
                $disk = $id ? AssetContainer::find($id) : AssetContainer::all()->first();
                $asset = $disk?->makeAsset($path);
            } else {
                if (preg_match('~^https?://~i', $path)) {
                    $urls[] = $path;

                    continue;
                }
                $disk = Storage::disk($config['images_disk']);
                $missing = $missing || ($checkImages && ! $disk->exists($path));
                $urls[] = url($disk->url($path));

                continue;
            }

            $missing = $missing || ($checkImages && (! $asset || ! $asset->disk()->exists($asset->path())));
            $url = $asset?->absoluteUrl();
            if ($url) {
                $urls[] = url($url);
            }
        }

        return [array_values(array_unique($urls)), $missing];
    }
}
