<?php

namespace Goldnead\StatamicStorefront\Support;

use Goldnead\StatamicOffers\ServiceProvider as OffersProvider;
use Goldnead\StatamicOffers\Support\CartCoupon;
use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Cart
{
    private const COOKIE = 'storefront_cart';

    public function __construct(private Products $products) {}

    private function active(): Builder
    {
        return DB::table('storefront_carts')->where('expires_at', '>', now());
    }

    public function tokenHash(): string
    {
        return hash('sha256', (string) request()->cookie(self::COOKIE));
    }

    public function currentId(): ?int
    {
        return $this->current()->value('id');
    }

    public function clearPaid(int $id): void
    {
        DB::transaction(function () use ($id) {
            $cart = DB::table('storefront_carts')->where('id', $id);
            if ($cart->lockForUpdate()->first()) {
                DB::table('storefront_cart_lines')->where('cart_id', $id)->delete();
                $cart->delete();
            }
        });
    }

    public function subtractPaid(int $id, array $quantities, ?string $coupon = null): void
    {
        DB::transaction(function () use ($id, $quantities, $coupon) {
            $cart = DB::table('storefront_carts')->where('id', $id);
            if (! ($row = $cart->lockForUpdate()->first())) {
                return;
            }

            $lines = DB::table('storefront_cart_lines')->where('cart_id', $id);
            foreach ($quantities as $handle => $quantity) {
                $line = (clone $lines)->where('handle', $handle);
                $remaining = (int) $line->value('quantity') - $quantity;
                if ($remaining <= 0) {
                    $line->delete();
                } else {
                    $line->update(['quantity' => $remaining, 'updated_at' => now()]);
                }
            }

            if (! $lines->exists()) {
                $cart->delete();
            } elseif ($coupon !== null && ($row->coupon_code ?? null) === $coupon) {
                $cart->update(['coupon_code' => null]);
            }
        });
    }

    private function current(): Builder
    {
        return $this->active()->where('token_hash', $this->tokenHash());
    }

    private function renew(?int $id, string $token, ?string $user = null): int
    {
        $days = (int) config('storefront.cart.lifetime_days', 30);
        $values = ['token_hash' => hash('sha256', $token), 'updated_at' => now(), 'expires_at' => now()->addDays($days)];
        if ($user !== null) {
            $values['user_id'] = $user;
        }
        if ($id === null) {
            $id = DB::table('storefront_carts')->insertGetId($values + ['created_at' => now()]);
        } else {
            DB::table('storefront_carts')->where('id', $id)->update($values);
        }

        Cookie::queue(self::COOKIE, $token, $days * 1440);
        request()->cookies->set(self::COOKIE, $token);

        return $id;
    }

    public function login(string $user, ?string $guard = null): void
    {
        $user = ($guard ?? auth()->getDefaultDriver()).':'.$user;
        DB::transaction(function () use ($user) {
            $browser = $this->current()->lockForUpdate()->first();
            if ($browser && $browser->user_id !== null && $browser->user_id !== $user) {
                Cookie::expire(self::COOKIE);
                request()->cookies->remove(self::COOKIE);
                $browser = null;
            }

            $cart = $browser ?? $this->active()->where('user_id', $user)->latest('updated_at')->latest('id')->lockForUpdate()->first();
            if ($cart && ($cart->user_id === null || $cart->user_id === $user)) {
                $this->renew($cart->id, Str::random(40), $user);
            }
        });
    }

    public function change(string $handle, int $quantity, bool $add): void
    {
        DB::transaction(function () use ($handle, $quantity, $add) {
            $id = $this->current()->lockForUpdate()->value('id');
            $line = DB::table('storefront_cart_lines')->where('cart_id', $id)->where('handle', $handle);
            $previous = $line->value('quantity');
            if (! $add && $previous === null) {
                throw ValidationException::withMessages(['handle' => __('storefront::messages.cart.invalid')]);
            }
            if ($add) {
                $quantity += (int) $previous;
            }
            if ($quantity > 0) {
                $this->validateLine($handle, $quantity, $id, $add);
            }

            $user = auth()->id();
            $owner = $user === null ? null : auth()->getDefaultDriver().':'.$user;
            $id = $this->renew($id, $id ? request()->cookie(self::COOKIE) : Str::random(40), $id ? null : $owner);
            if ($quantity === 0) {
                $line->delete();
            } elseif ($previous !== null) {
                $line->update(['quantity' => $quantity, 'updated_at' => now()]);
            } else {
                DB::table('storefront_cart_lines')->insert(['cart_id' => $id, 'handle' => $handle, 'quantity' => $quantity, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /**
     * Checkouts this cart started that were neither paid nor ended.
     *
     * @return Collection<int, Payment>
     */
    public function unpaid(int $id): Collection
    {
        return Payment::query()->whereNull('fulfilled_at')
            ->whereIn('status', [Payment::STATUS_INITIATED, Payment::STATUS_OPEN])
            ->where('meta->storefront_cart_id', $id)->get();
    }

    /**
     * Paid, but a listener failed, so nothing was delivered and the goods are still in this cart.
     *
     * Not when the money went back, and not once the paid goods left the cart,
     * whoever took them out: what is in it then is another order.
     *
     * `fulfilled_at` is set before the listeners run, so a payment fulfilled a
     * moment ago that has not cleared the cart is still on its way. Only for a
     * while: a delivery that died half way must not lock the cart for good.
     *
     * @return Collection<int, Payment>
     */
    public function undelivered(int $id): Collection
    {
        $payments = Payment::query()
            ->where(fn ($query) => $query->whereNull('fulfilled_at')->orWhere('fulfilled_at', '>=', now()->subMinutes(15)))
            ->where('status', Payment::STATUS_PAID)
            ->whereNull('charged_back_at')->whereColumn('refunded_cent', '<', 'amount_cent')
            ->where('meta->storefront_cart_id', $id)->whereNull('meta->storefront_cart_applied')->get();
        if ($payments->isEmpty()) {
            return $payments;
        }
        $inCart = DB::table('storefront_cart_lines')->where('cart_id', $id)->pluck('handle', 'handle')->all();

        return $payments->filter(fn (Payment $payment) => array_intersect_key($payment->meta['storefront_cart_lines'] ?? [], $inCart) !== []);
    }

    /** What a buyer reserved before turning back at the provider is still available to them. */
    private function find(string $handle, int $quantity, ?int $cartId): ?array
    {
        $item = $this->products->find($handle);
        if ($cartId !== null && $item && $item['available'] !== null && $quantity > $item['available']) {
            $own = (int) $this->unpaid($cartId)->where('stock_status', 'held')->sum(fn (Payment $payment) => $payment->meta['storefront_cart_lines'][$handle] ?? 0);
            $item = $own ? $this->products->find($handle, own: $own) : $item;
        }

        return $item;
    }

    private function validateLine(string $handle, int $quantity, ?int $cartId, bool $add): void
    {
        $item = $this->find($handle, $quantity, $cartId);
        if (! $item) {
            throw ValidationException::withMessages(['handle' => __('storefront::messages.cart.invalid')]);
        }
        $available = $item['available'];
        if ($available !== null && $quantity > $available) {
            throw ValidationException::withMessages(['quantity' => __('storefront::messages.cart.not_enough_stock', compact('available'))]);
        }
        $max = (int) config('storefront.cart.max_quantity', 99);
        if ($quantity > $max) {
            throw ValidationException::withMessages(['quantity' => __('storefront::messages.cart.maximum', compact('max'))]);
        }

        if ($add && $cartId !== null) {
            $others = DB::table('storefront_cart_lines')->where('cart_id', $cartId)->where('handle', '!=', $handle);
            foreach ($others->pluck('handle') as $other) {
                $currency = $this->products->find($other)['currency'] ?? null;
                if ($currency !== null && $currency !== $item['currency']) {
                    throw ValidationException::withMessages(['handle' => __('storefront::messages.cart.currency_mismatch')]);
                }
            }
        }
    }

    public function applyCoupon(string $code): void
    {
        DB::transaction(function () use ($code) {
            $cart = $this->current()->lockForUpdate()->first();
            if ($cart && property_exists($cart, 'coupon_code') && trim($code) !== '' && mb_strlen($code) <= 191) {
                [$lines] = $this->contents($cart->id);
                $quote = $this->quoteCoupon($code, $lines, $cart->id);
                if ($quote !== null) {
                    DB::table('storefront_carts')->where('id', $cart->id)
                        ->update(['coupon_code' => $quote['code'], 'updated_at' => now()]);

                    return;
                }
            }

            throw ValidationException::withMessages(['coupon' => __('storefront::messages.coupon.invalid')]);
        });
    }

    public function removeCoupon(): void
    {
        if (isset($this->current()->first()->coupon_code)) {
            $this->current()->update(['coupon_code' => null, 'updated_at' => now()]);
        }
    }

    private function quoteCoupon(?string $code, array $lines, ?int $cartId): ?array
    {
        if ($code === null || ! $lines || ! class_exists(CartCoupon::class) || ! app()->providerIsLoaded(OffersProvider::class)) {
            return null;
        }

        $items = array_map(fn ($line) => [
            'handle' => $line['handle'],
            'quantity' => (int) $line['quantity'],
            'amount_cent' => $line['unit_amount_cent'],
            'price_bound' => $line['price_bound'],
        ], $lines);

        // The buyer's own open checkout may hold the last use. Offers before 1.24 ignores the argument.
        $own = $this->unpaid((int) $cartId)->filter(fn (Payment $payment) => strcasecmp((string) $payment->discount_code, trim($code)) === 0)->count();
        $quote = CartCoupon::quote($code, $items, $lines[0]['currency'], $own);

        return empty($quote['code']) ? null : $quote;
    }

    private function contents(int $id): array
    {
        $lines = $unavailable = [];
        $rows = DB::table('storefront_cart_lines')->where('cart_id', $id)->orderBy('id')->get();
        foreach ($rows as $row) {
            $item = $this->find($row->handle, $row->quantity, $id);
            if (! $item || $item['sold_out'] || ($lines && $item['currency'] !== $lines[0]['currency'])) {
                $unavailable[] = $row->handle;

                continue;
            }

            $amount = $row->quantity * $item['amount_cent'];
            $lines[] = [
                'handle' => $row->handle, 'name' => $item['name'], 'quantity' => $row->quantity, 'available' => $item['available'],
                'currency' => $item['currency'], 'digital' => $item['digital'], 'price_bound' => $item['price_bound'], 'unit_amount_cent' => $item['amount_cent'], 'unit_amount' => $item['amount'],
                'line_amount_cent' => $amount, 'line_amount' => Products::format($amount, $item['currency']),
            ];
        }

        return [$lines, $unavailable];
    }

    public function view(): array
    {
        $cart = $this->current()->first();
        [$lines, $unavailable] = $cart ? $this->contents($cart->id) : [[], []];
        $code = $cart->coupon_code ?? null;
        $quote = $this->quoteCoupon($code, $lines, $cart->id ?? null);
        $discount = $quote['discount_cent'] ?? 0;
        $currency = $lines[0]['currency'] ?? config('statamic-payments.currency', 'EUR');
        $total = array_sum(array_column($lines, 'line_amount_cent'));

        return [
            'lines' => $lines,
            'requires_consent' => in_array(true, array_column($lines, 'digital'), true),
            'unavailable' => $unavailable,
            'total_amount_cent' => $total,
            'total_amount' => Products::format($total, $currency),
            'coupon' => $code,
            'coupon_invalid' => $code !== null && $quote === null,
            'discount_cent' => $discount,
            'discount' => Products::format($discount, $currency),
            'payable_cent' => $total - $discount,
            'payable' => Products::format($total - $discount, $currency),
            'count' => array_sum(array_column($lines, 'quantity')),
        ];
    }
}
