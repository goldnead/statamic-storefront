<?php

namespace Goldnead\StatamicStorefront\Mail;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\PaymentDetails;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\OrderTemplate;
use Goldnead\StatamicStorefront\Support\Products;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

class OrderConfirmation extends Mailable
{
    private Content $orderContent;

    public function __construct(Payment $payment)
    {
        $items = [];
        foreach ($payment->items as $item) {
            $amount = Products::format($item->amount_cent * $item->quantity, $payment->currency);
            $items[] = ($item->isShipping() ? '' : $item->quantity.' × ').($item->name ?? $item->product).' '.$amount;
        }
        if ($payment->discount_cent > 0) {
            $items[] = __('storefront::messages.coupon.discount').' -'.Products::format($payment->discount_cent, $payment->currency);
        }
        $data = [
            'items' => implode("\n", $items),
            'address' => PaymentDetails::shippingText($payment) ?? __('storefront::messages.shipping.pickup'),
            'total' => Products::format($payment->amount_cent, $payment->currency),
        ];

        $template = app(OrderTemplate::class)->render($data);
        $this->subject($template['subject'] ?? __('storefront::messages.checkout.subject'));
        $this->orderContent = $template
            ? new Content(htmlString: $template['html'])
            : new Content(view: 'statamic-storefront::mail.order', with: $data);
    }

    public function content(): Content
    {
        return $this->orderContent;
    }
}
