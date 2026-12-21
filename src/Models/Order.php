<?php

namespace Goldnead\StatamicStorefront\Models;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicStorefront\Events\OrderPacked;
use Goldnead\StatamicStorefront\Events\OrderShipped;
use Goldnead\StatamicStorefront\Jobs\SendShippingNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property int $payment_id
 * @property string $status
 * @property string|null $carrier
 * @property string|null $tracking_number
 * @property string|null $tracking_url
 * @property Carbon|null $shipped_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Order extends Model
{
    public const SHIPPING_RULES = [
        'carrier' => ['nullable', 'string', 'max:64'],
        'tracking_number' => ['nullable', 'string', 'max:128'],
        'tracking_url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
    ];

    protected $table = 'shop_orders';

    protected $fillable = ['payment_id'];

    protected $attributes = ['status' => 'paid'];

    protected $casts = ['shipped_at' => 'datetime'];

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return Builder<Order> */
    public static function forCp(): Builder
    {
        return self::query()->whereHas('payment', fn ($query) => Brands::only($query, Brands::readerId()));
    }

    public function physicalItems()
    {
        $payment = $this->payment;

        return $payment->items->filter(fn ($item) => ! $item->isShipping()
            && isset($payment->meta['storefront_cart_lines'][$item->product])
            && ! ($item->meta['digital'] ?? false));
    }

    public function allows(string $to): bool
    {
        return match ($this->status) {
            'paid' => in_array($to, ['packed', 'shipped', 'cancelled'], true),
            'packed' => in_array($to, ['shipped', 'cancelled'], true),
            'shipped' => in_array($to, ['partially_returned', 'returned'], true),
            'partially_returned' => $to === 'returned',
            default => false,
        };
    }

    public function transition(string $to, ?string $userId = null, array $shipping = []): void
    {
        DB::transaction(function () use ($to, $userId, $shipping) {
            $order = self::query()->lockForUpdate()->findOrFail($this->id);
            if (! $order->allows($to)) {
                throw ValidationException::withMessages(['status' => __('storefront::orders.invalid')]);
            }

            $from = $order->status;
            if ($to === 'shipped') {
                $order->forceFill(Validator::make($shipping, self::SHIPPING_RULES)->validate());
                $order->shipped_at = now();
            }
            $order->status = $to;
            $order->save();
            DB::table('shop_order_events')->insert([
                'order_id' => $order->id,
                'from' => $from,
                'to' => $to,
                'user_id' => $userId,
                'created_at' => now(),
            ]);

            if ($to === 'shipped') {
                SendShippingNotice::dispatch($order->payment_id)->beforeCommit();
            }

            DB::afterCommit(function () use ($order, $to) {
                if ($to === 'packed') {
                    OrderPacked::dispatch($order);
                } elseif ($to === 'shipped') {
                    OrderShipped::dispatch($order);
                }
            });
        });
        $this->refresh();
    }
}
