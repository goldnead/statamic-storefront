<?php

namespace Goldnead\StatamicStorefront\Mail;

use Goldnead\StatamicStorefront\Integrations\EmailTemplates\ShippingTemplate;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

class ShippingNotice extends Mailable
{
    private Content $notice;

    public function __construct(Order $order)
    {
        $data = [
            'items' => $order->payment->items->reject->isShipping()
                ->map(fn ($item) => $item->quantity.' × '.($item->name ?? $item->product))->implode("\n"),
            'carrier' => $order->carrier ?? '',
            'tracking_number' => $order->tracking_number ?? '',
            'tracking_url' => $order->tracking_url ?? '',
        ];
        $template = app(ShippingTemplate::class)->render($data);
        $this->subject($template['subject'] ?? __('storefront::orders.subject'));
        $this->notice = $template
            ? new Content(htmlString: $template['html'])
            : new Content(view: 'statamic-storefront::mail.shipping', with: $data);
    }

    public function content(): Content
    {
        return $this->notice;
    }
}
