<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicStorefront\Mail\StockAlertMail;
use Goldnead\StatamicStorefront\Models\StockAlert;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;

// Runs synchronously after the response. Never queue the plaintext token.
class ConfirmStockAlert
{
    use Localizable;

    public function __construct(private StockAlert $alert, private string $name, private string $token) {}

    public function handle(): void
    {
        $this->withLocale($this->alert->locale, function () {
            $confirm = StockAlert::baseUrl($this->alert->site).route('statamic.storefront.stock-alert.confirm', ['token' => $this->token], false);
            Mail::to($this->alert->email)->send(new StockAlertMail($this->name, $this->alert->unsubscribeUrl(), $confirm));
        });
    }
}
