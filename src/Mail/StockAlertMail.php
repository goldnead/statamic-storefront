<?php

namespace Goldnead\StatamicStorefront\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

class StockAlertMail extends Mailable
{
    public function __construct(
        public string $productName,
        public string $unsubscribeUrl,
        public ?string $confirmUrl = null,
        public ?string $pageUrl = null,
    ) {
        $this->subject(__('storefront::alerts.'.($confirmUrl ? 'request' : 'available'), ['product' => $productName]));
    }

    public function content(): Content
    {
        return new Content(view: 'statamic-storefront::stock-alert.mail');
    }
}
