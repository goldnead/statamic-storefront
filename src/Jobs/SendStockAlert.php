<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicStorefront\Mail\StockAlertMail;
use Goldnead\StatamicStorefront\Models\StockAlert;
use Goldnead\StatamicStorefront\Support\Products;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use RuntimeException;
use Throwable;

class SendStockAlert implements ShouldQueue
{
    use Localizable, Queueable;

    public int $timeout = 60;

    public int $tries = 5;

    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $alertId, public string $claim) {}

    public function handle(Products $products): void
    {
        Cache::lock('storefront:stock-alert:'.$this->alertId, 120)->block(5, function () use ($products) {
            $alert = $this->reservation()->first();
            if (! $alert) {
                return;
            }

            $item = $products->find($alert->handle);
            if (! $item || $alert->confirmed_at < now()->subMonthsNoOverflow(12)->toDateTimeString()) {
                $this->reservation()->delete();

                return;
            }
            if ($item['available'] !== null && $item['available'] <= 0) {
                $this->releaseClaim();

                return;
            }

            $this->withLocale($alert->locale, function () use ($alert, $item) {
                $mail = new StockAlertMail($item['name'], $alert->unsubscribeUrl(), pageUrl: $alert->page_url);
                if (Mail::to($alert->email)->send($mail) === null) {
                    throw new RuntimeException(__('storefront::alerts.suppressed'));
                }
            });
            // Do not immediately retry an accepted message if cleanup fails.
            try {
                $this->reservation()->delete();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        $this->releaseClaim();
    }

    /** @return Builder<StockAlert> */
    private function reservation(): Builder
    {
        return StockAlert::whereKey($this->alertId)->where('claimed_at', $this->claim)->whereNotNull('confirmed_at');
    }

    private function releaseClaim(): void
    {
        $this->reservation()->update(['claimed_at' => null]);
    }
}
