<?php

namespace Goldnead\StatamicStorefront\Integrations\EmailTemplates;

use Goldnead\StatamicStorefront\Events\ReturnReceived;

class ReturnTemplate extends OrderTemplate
{
    protected const SLUG = 'storefront_return_received';

    public function register(): void
    {
        if (! app()->bound('email-templates.registry')) {
            return;
        }

        app('email-templates.registry')->register([
            'slug' => self::SLUG,
            'addon' => 'Storefront',
            'title' => fn () => __('storefront::returns.subject'),
            'trigger' => fn () => __('storefront::returns.trigger'),
            'event' => ReturnReceived::class,
            'placeholders' => ['items' => ['label' => fn () => __('storefront::orders.items'), 'example' => '1 × Shirt']],
            'defaults' => fn () => [
                'title' => __('storefront::returns.subject'),
                'subject' => __('storefront::returns.subject'),
                'body' => '<pre>{{ items }}</pre><p>'.__('storefront::returns.separate').'</p>',
            ],
        ]);
    }
}
