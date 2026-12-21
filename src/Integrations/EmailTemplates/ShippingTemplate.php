<?php

namespace Goldnead\StatamicStorefront\Integrations\EmailTemplates;

use Goldnead\StatamicStorefront\Events\OrderShipped;

class ShippingTemplate extends OrderTemplate
{
    protected const SLUG = 'storefront_shipping_notice';

    public function register(): void
    {
        if (! app()->bound('email-templates.registry')) {
            return;
        }

        $placeholders = [];
        foreach (['items' => '2 × CD', 'carrier' => 'DHL', 'tracking_number' => '123456', 'tracking_url' => 'https://example.org/123456'] as $key => $example) {
            $placeholders[$key] = ['label' => fn () => __('storefront::orders.'.$key), 'example' => $example];
        }

        app('email-templates.registry')->register([
            'slug' => self::SLUG,
            'addon' => 'Storefront',
            'title' => fn () => __('storefront::orders.subject'),
            'trigger' => fn () => __('storefront::orders.trigger'),
            'event' => OrderShipped::class,
            'placeholders' => $placeholders,
            'defaults' => fn () => [
                'title' => __('storefront::orders.subject'),
                'subject' => __('storefront::orders.subject'),
                'body' => '<pre>{{ items }}</pre><p>{{ carrier }} {{ tracking_number }}</p><p><a href="{{ tracking_url }}">{{ tracking_url }}</a></p>',
            ],
        ]);
    }
}
