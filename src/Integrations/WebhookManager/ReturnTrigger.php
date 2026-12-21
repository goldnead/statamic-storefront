<?php

namespace Goldnead\StatamicStorefront\Integrations\WebhookManager;

use Goldnead\WebhookManager\Contracts\TriggerInterface;
use Goldnead\WebhookManager\ValueObjects\TriggerEvent;

class ReturnTrigger implements TriggerInterface
{
    public function handle(): string
    {
        return 'storefront.return_received';
    }

    public function label(): string
    {
        return __('storefront::returns.subject');
    }

    public function sourceType(): string
    {
        return 'storefront';
    }

    public function build(mixed $source, array $context = []): TriggerEvent
    {
        $return = $source->return;
        $order = $return->order;
        $at = $return->received_at->toImmutable();

        return new TriggerEvent(
            triggerHandle: $this->handle(),
            sourceType: $this->sourceType(),
            sourceReference: (string) $return->id,
            payload: [
                'event' => $this->handle(),
                'event_id' => $this->handle().'.'.$return->id,
                'occurred_at' => $at->toAtomString(),
                'order_id' => $order->id,
                'payment_id' => $order->payment_id,
                'return_id' => $return->id,
                'lines' => $return->lines->map->only(['payment_item_id', 'sku', 'quantity', 'resellable'])->all(),
            ],
            isReplay: (bool) ($context['replay'] ?? false),
            eventAt: $at,
        );
    }
}
