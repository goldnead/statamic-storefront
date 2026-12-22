<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Jobs\ConfirmStockAlert;
use Goldnead\StatamicStorefront\Models\StockAlert;
use Goldnead\StatamicStorefront\Support\Products;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Statamic\Facades\Site;

class StockAlertController
{
    public function store(Request $request, Products $products): Response
    {
        $requested = $request->input('site');
        $site = (is_string($requested) ? Site::all()->get($requested) : null) ?? Site::default();
        app()->setLocale($site->lang());

        $input = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'handle' => ['required', 'string', 'max:191'],
            'website' => ['prohibited'],
        ]);

        if ($input->passes() && StockAlert::installed()) {
            $handle = $request->input('handle');
            $item = $products->find($handle);
            if ($item && $item['sold_out'] && Product::forBrand()->where(function ($query) use ($handle) {
                $query->where('handle', $handle)->orWhereHas('variants', fn ($q) => $q->where('sku', $handle)->where('retired', false));
            })->exists()) {
                $email = Str::lower($request->input('email'));
                $key = 'storefront:confirmation:'.hash('sha256', $email);
                // Wait, so a second product for the same address is not dropped.
                Cache::lock($key.':lock', 10)->block(12, function () use ($key, $request, $email, $handle, $item, $site) {
                    if (! RateLimiter::tooManyAttempts($key, 3)) {
                        $this->subscribe($request, $email, $handle, $item['name'], $key, $site->handle());
                    }
                });
            }
        }

        return $this->page('inbox');
    }

    private function subscribe(Request $request, string $email, string $handle, string $name, string $limit, string $site): void
    {
        $base = StockAlert::baseUrl($site);
        $previous = url()->previous();
        $local = in_array(parse_url($previous, PHP_URL_SCHEME), ['http', 'https'], true)
            && parse_url($previous, PHP_URL_HOST) === parse_url($base, PHP_URL_HOST)
            && parse_url($previous, PHP_URL_PORT) === parse_url($base, PHP_URL_PORT)
            && parse_url($previous, PHP_URL_SCHEME) === parse_url($base, PHP_URL_SCHEME)
            && ! str_contains($previous, '\\') && parse_url($previous, PHP_URL_USER) === null;

        $token = Str::random(64);
        $values = [
            'token_hash' => hash('sha256', $token),
            'locale' => Str::limit(app()->getLocale(), 10, ''),
            'site' => $site,
            // A feed link may have opened the page with another size preselected.
            'page_url' => $local ? preg_replace('/([?&]variant=)[^&#]*/', '${1}'.rawurlencode($handle), $previous) : null,
        ];
        $key = compact('email', 'handle');
        // An expired request may still be waiting for the daily cleanup.
        StockAlert::where($key)->whereNull('confirmed_at')->where('created_at', '<', now()->subDays(7))->delete();
        $alert = StockAlert::firstOrCreate($key, $values);

        if (! $alert->wasRecentlyCreated) {
            $updated = StockAlert::whereKey($alert->getKey())->whereNull('confirmed_at')
                ->where('updated_at', '<', now()->subMinutes(10))->update($values);
            if (! $updated) {
                return;
            }
            $alert->fill($values);
        }

        RateLimiter::hit($limit, 3600);
        dispatch(new ConfirmStockAlert($alert, $name, $token))->afterResponse();
    }

    public function confirm(Request $request, string $token): Response
    {
        abort_unless(StockAlert::installed(), 404);
        $query = StockAlert::where('token_hash', hash('sha256', $token))
            ->where('created_at', '>=', now()->subDays(7));
        $alert = $query->firstOrFail();
        app()->setLocale($alert->locale);
        if ($request->isMethod('post')) {
            $query->whereNull('confirmed_at')->update(['confirmed_at' => now()]);

            return $this->page('confirmed');
        }

        return $this->page('confirm', true);
    }

    public function unsubscribe(Request $request, string $id, string $hash): Response
    {
        if (StockAlert::installed()) {
            $query = StockAlert::whereKey($id)->where('token_hash', $hash);
            if ($alert = $query->first()) {
                app()->setLocale($alert->locale);
                if (! $request->isMethod('post')) {
                    return $this->page('unsubscribe', true);
                }
                StockAlert::deliveryLock($alert->id)->block(65, fn () => $query->delete());
            }
        }

        return $this->page('removed');
    }

    private function page(string $message, bool $button = false): Response
    {
        return response()->view('statamic-storefront::stock-alert.page', compact('message', 'button'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
