<?php

namespace Goldnead\StatamicStorefront\Integrations\WebhookManager;

use Goldnead\WebhookManager\Contracts\TriggerInterface;
use Goldnead\WebhookManager\ValueObjects\TriggerEvent;

class OrderTrigger implements TriggerInterface
{
    public function __construct(private string $status) {}

    public function handle(): string
    {
        return 'storefront.order_'.$this->status;
    }

    public function label(): string
    {
        return __('storefront::orders.order_'.$this->status);
    }

    public function sourceType(): string
    {
        return 'storefront';
    }

    public function build(mixed $source, array $context = []): TriggerEvent
    {
        $order = $source->order;
        $at = $order->updated_at->toImmutable();

        return new TriggerEvent(
            triggerHandle: $this->handle(),
            sourceType: $this->sourceType(),
            sourceReference: (string) $order->id,
            payload: [
                'event' => $this->handle(),
                'event_id' => $this->handle().'.'.$order->id,
                'occurred_at' => $at->toAtomString(),
                'order_id' => $order->id,
                'payment_id' => $order->payment_id,
                'status' => $order->status,
                'carrier' => $order->carrier,
                'tracking_number' => $order->tracking_number,
                'tracking_url' => $order->tracking_url,
            ],
            isReplay: (bool) ($context['replay'] ?? false),
            eventAt: $at,
        );
    }
}
