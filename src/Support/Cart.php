<?php

namespace Goldnead\StatamicStorefront\Support;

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

    public function subtractPaid(int $id, array $quantities): void
    {
        DB::transaction(function () use ($id, $quantities) {
            $cart = DB::table('storefront_carts')->where('id', $id);
            if (! $cart->lockForUpdate()->first()) {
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
                $this->validateLine($handle, $quantity, $add ? $id : null);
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

    private function validateLine(string $handle, int $quantity, ?int $cartId): void
    {
        $item = $this->products->find($handle);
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

        if ($cartId !== null) {
            $others = DB::table('storefront_cart_lines')->where('cart_id', $cartId)->where('handle', '!=', $handle);
            foreach ($others->pluck('handle') as $other) {
                $currency = $this->products->find($other)['currency'] ?? null;
                if ($currency !== null && $currency !== $item['currency']) {
                    throw ValidationException::withMessages(['handle' => __('storefront::messages.cart.currency_mismatch')]);
                }
            }
        }
    }

    public function view(): array
    {
        $lines = $unavailable = [];
        $rows = DB::table('storefront_cart_lines')->where('cart_id', $this->current()->select('id'))->orderBy('id')->get();
        foreach ($rows as $row) {
            $item = $this->products->find($row->handle);
            if (! $item || $item['sold_out'] || ($lines && $item['currency'] !== $lines[0]['currency'])) {
                $unavailable[] = $row->handle;

                continue;
            }

            $amount = $row->quantity * $item['amount_cent'];
            $lines[] = [
                'handle' => $row->handle, 'name' => $item['name'], 'quantity' => $row->quantity, 'available' => $item['available'],
                'currency' => $item['currency'], 'digital' => $item['digital'], 'unit_amount_cent' => $item['amount_cent'], 'unit_amount' => $item['amount'],
                'line_amount_cent' => $amount, 'line_amount' => Products::format($amount, $item['currency']),
            ];
        }
        $total = array_sum(array_column($lines, 'line_amount_cent'));

        return [
            'lines' => $lines,
            'requires_consent' => in_array(true, array_column($lines, 'digital'), true),
            'unavailable' => $unavailable,
            'total_amount_cent' => $total,
            'total_amount' => Products::format($total, $lines[0]['currency'] ?? config('statamic-payments.currency', 'EUR')),
            'count' => array_sum(array_column($lines, 'quantity')),
        ];
    }
}
