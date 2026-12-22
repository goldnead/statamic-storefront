<?php

namespace Goldnead\StatamicStorefront\Support;

use Goldnead\BrandContext\Settings\SettingsManager;
use Goldnead\StatamicPayments\Support\Shipping;
use Illuminate\Validation\ValidationException;

class ShippingRates
{
    public const MAX_LABEL_LENGTH = 191;

    private const EU_EXCLUDING_DE = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    public function methods(string $country): array
    {
        $country = strtoupper(trim($country));
        $zone = match (true) {
            $country === 'DE' => 'de',
            in_array($country, self::EU_EXCLUDING_DE, true) => 'eu',
            default => throw ValidationException::withMessages([
                'country' => __('storefront::messages.shipping.country_not_served', ['country' => $country]),
            ]),
        };

        $overrides = app()->bound(SettingsManager::class)
            ? app(SettingsManager::class)->for('storefront')->overrides()
            : [];
        $methods = [];
        foreach (config("storefront.shipping.zones.$zone", []) as $method) {
            $path = "shipping.by_handle.$zone.{$method['handle']}";
            $fields = ['amount_cent', 'free_from_cent'];
            if ($zone === 'de') {
                $fields[] = 'pickup';
            }
            foreach ($fields as $field) {
                if (array_key_exists("$path.$field", $overrides)) {
                    $method[$field] = $overrides["$path.$field"];
                }
            }

            if ($zone !== 'de' && $method['pickup']) {
                continue;
            }

            $method['label'] = $this->label($method, $overrides["$path.label"] ?? null);
            $method['amount'] = null;
            $methods[] = $method;
        }

        return $methods;
    }

    private function label(array $method, mixed $override): string
    {
        foreach ([$override, $method['label'] ?? null] as $label) {
            if (is_string($label) && trim($label) !== '') {
                return mb_substr(trim($label), 0, self::MAX_LABEL_LENGTH);
            }
        }

        $default = match ($method['handle']) {
            'standard' => __('storefront::messages.shipping.standard'),
            'pickup' => __('storefront::messages.shipping.pickup'),
            default => $method['handle'],
        };

        $fallback = is_string($default) && trim($default) !== '' ? $default : $method['handle'];

        return mb_substr(trim($fallback), 0, self::MAX_LABEL_LENGTH);
    }

    public function forCart(Cart $cart, string $country, ?int $discountCent = null): ?array
    {
        // Products::find only admits physical merchandise to the live cart.
        $view = $cart->view();
        if (! $view['lines']) {
            return null;
        }

        $subtotal = max(0, $view['total_amount_cent'] - max(0, $discountCent ?? $view['discount_cent']));
        $rates = [];
        foreach ($this->methods($country) as $method) {
            if ($method['free_from_cent'] !== null && $subtotal >= $method['free_from_cent']) {
                $method['amount_cent'] = 0;
            }

            $method['amount'] = Products::format($method['amount_cent'], $view['lines'][0]['currency']);
            $method['free'] = $method['amount_cent'] === 0;
            $rates[] = $method;
        }

        return $rates;
    }

    public function quote(Cart $cart, string $country, string $method, ?int $discountCent = null): ?Shipping
    {
        $rates = $this->forCart($cart, $country, $discountCent);
        if ($rates === null) {
            return null;
        }

        foreach ($rates as $rate) {
            if ($rate['handle'] === $method) {
                return new Shipping($method, $rate['label'], $rate['amount_cent'], ! $rate['pickup']);
            }
        }

        throw ValidationException::withMessages(['method' => __('storefront::messages.shipping.invalid_method')]);
    }
}
