<?php

namespace Goldnead\StatamicStorefront\Mail;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicStorefront\Integrations\EmailTemplates\ReturnTemplate;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

class ReturnNotice extends Mailable
{
    private Content $notice;

    public function __construct(ShopReturn $return, Payment $payment)
    {
        $names = $payment->items->pluck('name', 'id');
        $data = ['items' => $return->lines->map(fn ($line) => $line->quantity.' × '.($names[$line->payment_item_id] ?? $line->sku))->implode("\n")];
        $template = app(ReturnTemplate::class)->render($data);
        $this->subject($template['subject'] ?? __('storefront::returns.subject'));
        $this->notice = $template
            ? new Content(htmlString: $template['html'])
            : new Content(view: 'statamic-storefront::mail.return', with: $data);
    }

    public function content(): Content
    {
        return $this->notice;
    }
}
