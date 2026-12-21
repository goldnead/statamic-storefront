<?php

namespace Goldnead\StatamicStorefront\Integrations\EmailTemplates;

use Goldnead\StatamicPayments\Events\PaymentPaid;
use Throwable;

class OrderTemplate
{
    protected const SLUG = 'storefront_order_confirmation';

    private const FACADE = '\Goldnead\EmailTemplates\Facades\EmailTemplates';

    private const MERGE = '\Goldnead\EmailTemplates\Support\MergeVariables';

    public function register(): void
    {
        if (! app()->bound('email-templates.registry')) {
            return;
        }

        $placeholders = [];
        foreach (['items' => '2 × CD 30,00 EUR', 'address' => 'Maria Beispiel, Berlin', 'total' => '34,90 EUR'] as $key => $example) {
            $placeholders[$key] = ['label' => fn () => __('storefront::messages.checkout.'.$key), 'example' => $example];
        }

        app('email-templates.registry')->register([
            'slug' => static::SLUG,
            'addon' => 'Storefront',
            'title' => fn () => __('storefront::messages.checkout.subject'),
            'trigger' => fn () => __('storefront::messages.checkout.trigger'),
            'event' => PaymentPaid::class,
            'placeholders' => $placeholders,
            'defaults' => fn () => [
                'title' => __('storefront::messages.checkout.subject'),
                'subject' => __('storefront::messages.checkout.subject'),
                'body' => '<pre>{{ items }}</pre><pre>{{ address }}</pre><p>'.__('storefront::messages.checkout.total').' {{ total }}</p>',
            ],
        ]);
    }

    public function render(array $variables): ?array
    {
        $facade = self::FACADE;
        $merge = self::MERGE;
        if (! class_exists($facade) || ! class_exists($merge)) {
            return null;
        }

        try {
            $template = $facade::resolve(static::SLUG);
            if (! $template || trim($template->body) === '') {
                return null;
            }

            return [
                'subject' => $merge::apply($template->subject, $variables, false),
                'html' => $merge::apply($template->body, $variables, true),
            ];
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
