<?php

namespace Goldnead\StatamicStorefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/**
 * @property int $id
 * @property string $email
 * @property string $handle
 * @property string $locale
 * @property string $token_hash
 * @property string|null $page_url
 * @property string|null $confirmed_at
 * @property string|null $claimed_at
 */
class StockAlert extends Model
{
    protected $table = 'storefront_stock_alerts';

    protected $fillable = ['email', 'handle', 'locale', 'token_hash', 'page_url'];

    public static function installed(): bool
    {
        return Schema::hasTable('storefront_stock_alerts');
    }

    public function unsubscribeUrl(): string
    {
        return URL::signedRoute('statamic.storefront.stock-alert.unsubscribe', [
            'id' => $this->getKey(), 'hash' => $this->token_hash,
        ]);
    }

    public static function pruneExpired(): void
    {
        self::whereNull('confirmed_at')->where('created_at', '<', now()->subDays(7))->delete();
        self::where('confirmed_at', '<', now()->subMonthsNoOverflow(12))->delete();
    }
}
