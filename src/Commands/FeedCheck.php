<?php

namespace Goldnead\StatamicStorefront\Commands;

use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicStorefront\Google\GoogleCatalogue;
use Illuminate\Console\Command;

class FeedCheck extends Command
{
    protected $signature = 'storefront:feed-check';

    public function handle(GoogleCatalogue $catalogue): int
    {
        if (Brands::mode() !== Brands::SINGLE && Brands::readerId() === null) {
            $this->error(__('storefront::feed.brand'));

            return self::FAILURE;
        }

        $issues = $catalogue->read(checkImages: true)['issues'];
        foreach ($issues as $handle => $reason) {
            $this->line($handle.'  '.__('storefront::feed.'.$reason));
        }
        if (! $issues) {
            $this->info(__('storefront::feed.ok'));
        }

        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
