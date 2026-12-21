<?php

namespace Goldnead\StatamicStorefront\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $id
 * @property int $order_id
 * @property int|null $withdrawal_id
 * @property string $status
 * @property string|null $user_id
 * @property string|null $note
 * @property string|null $request_key
 * @property Carbon|null $refund_requested_at
 * @property Carbon|null $received_at
 */
class ShopReturn extends Model
{
    protected $guarded = [];

    protected $casts = ['received_at' => 'datetime', 'refund_requested_at' => 'datetime'];

    public static function available(): bool
    {
        return Schema::hasTable('shop_returns') && Schema::hasTable('shop_return_lines');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<ShopReturnLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ShopReturnLine::class, 'return_id');
    }
}
