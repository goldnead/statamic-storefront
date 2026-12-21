<?php

namespace Goldnead\StatamicStorefront\Support;

use Goldnead\BrandContext\Contracts\ProvidesSettings;
use Goldnead\StatamicPayments\Support\Shipping;

class Settings implements ProvidesSettings
{
    public static function settingsNamespace(): string
    {
        return 'storefront';
    }

    public static function settingsConfigPath(): string
    {
        return 'storefront';
    }

    public static function settingsPermission(): string
    {
        return 'manage storefront settings';
    }

    // Brand Context compares saves with these defaults, including nullable thresholds.
    public static function registerDefaults(): void
    {
        foreach (['de', 'eu'] as $zone) {
            $methods = config("storefront.shipping.zones.$zone", []);
            config(["storefront.shipping.by_handle.$zone" => array_column($methods, null, 'handle')]);
        }
    }

    public static function settingsGroups(): array
    {
        $groups = [];
        foreach (['de', 'eu'] as $zone) {
            foreach (config("storefront.shipping.zones.$zone", []) as $method) {
                $path = "shipping.by_handle.$zone.{$method['handle']}";
                $fields = [
                    self::field($path, 'label', 'string', ['max' => ShippingRates::MAX_LABEL_LENGTH, 'nullable' => true]),
                    self::field($path, 'amount_cent', 'integer', ['min' => 0, 'max' => Shipping::MAX_CENT]),
                    self::field($path, 'free_from_cent', 'integer', ['min' => 0, 'nullable' => true]),
                ];
                if ($zone === 'de') {
                    $fields[] = self::field($path, 'pickup', 'boolean');
                }

                $groups[] = [
                    'title' => __("storefront::messages.shipping.$zone", ['method' => $method['handle']]),
                    'fields' => $fields,
                ];
            }
        }

        return $groups;
    }

    private static function field(string $path, string $name, string $type, array $options = []): array
    {
        return [
            'key' => "$path.$name",
            'type' => $type,
            'label' => __("storefront::messages.shipping.fields.$name.label"),
            'description' => __("storefront::messages.shipping.fields.$name.description"),
        ] + $options;
    }
}
