<?php

namespace Goldnead\StatamicStorefront\Models;

use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicProducts\Models\ProductVariant;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Statamic\Facades\Site;

/**
 * @property int $id
 * @property string $email
 * @property string $handle
 * @property string|null $site
 * @property string $locale
 * @property string $token_hash
 * @property string|null $page_url
 * @property string|null $confirmed_at
 * @property string|null $claimed_at
 */
class StockAlert extends Model
{
    protected $table = 'storefront_stock_alerts';

    protected $fillable = ['email', 'handle', 'site', 'locale', 'token_hash', 'page_url'];

    public static function installed(): bool
    {
        return Schema::hasTable('storefront_stock_alerts');
    }

    public static function deliveryLock(int $id): Lock
    {
        return Cache::lock('storefront:stock-alert:'.$id, 120);
    }

    public function discontinued(): bool
    {
        // Inactive products and variants can return. Only retire or delete permanently.
        return ! Product::where('handle', $this->handle)->exists()
            && ! ProductVariant::where('sku', $this->handle)->where('retired', false)->has('product')->exists();
    }

    public static function baseUrl(?string $handle): string
    {
        $site = Site::all()->get($handle) ?? Site::default();
        $url = $site->url();

        // Action routes live at the domain root, also for a site under /de/.
        return preg_match('~^https?://[^/]+~i', $url, $origin) ? $origin[0] : rtrim(config('app.url'), '/');
    }

    public function unsubscribeUrl(): string
    {
        return self::baseUrl($this->site).URL::signedRoute('statamic.storefront.stock-alert.unsubscribe', [
            'id' => $this->getKey(), 'hash' => $this->token_hash,
        ], absolute: false);
    }

    public static function pruneExpired(): void
    {
        self::whereNull('confirmed_at')->where('created_at', '<', now()->subDays(7))->delete();
        self::where('confirmed_at', '<', now()->subMonthsNoOverflow(12))->delete();
    }
}
