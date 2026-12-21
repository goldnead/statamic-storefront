<?php

namespace Goldnead\StatamicStorefront\Integrations\WebhookManager;

use Goldnead\StatamicPayments\Integrations\WebhookManager\WebhookPayload;
use Goldnead\StatamicStorefront\Events\OrderPacked;
use Goldnead\StatamicStorefront\Events\OrderShipped;
use Goldnead\StatamicStorefront\Events\ReturnReceived;
use Goldnead\WebhookManager\Contracts\TriggerInterface;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Illuminate\Support\Facades\Event;
use Throwable;

class OrderWebhooks
{
    public function register(): void
    {
        if (! app()->bound('webhook-manager') || ! interface_exists(TriggerInterface::class) || ! class_exists(TriggerDetected::class)) {
            return;
        }

        foreach (['packed' => OrderPacked::class, 'shipped' => OrderShipped::class, 'return_received' => ReturnReceived::class] as $status => $event) {
            try {
                $trigger = $event === ReturnReceived::class ? new ReturnTrigger : new OrderTrigger($status);
                app('webhook-manager')->registerTrigger($trigger);
                Event::listen($event, function ($event) use ($trigger) {
                    try {
                        WebhookPayload::runForBrand(
                            ($event instanceof ReturnReceived ? $event->return->order : $event->order)->payment->brand_id,
                            fn () => event(new TriggerDetected($trigger->build($event))),
                            $trigger->handle(),
                        );
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                });
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
