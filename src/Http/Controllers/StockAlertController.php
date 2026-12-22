<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicStorefront\Mail\StockAlertMail;
use Goldnead\StatamicStorefront\Models\StockAlert;
use Goldnead\StatamicStorefront\Support\Products;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class StockAlertController
{
    public function store(Request $request, Products $products): Response
    {
        $input = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'handle' => ['required', 'string', 'max:191'],
            'website' => ['prohibited'],
        ]);

        if ($input->passes() && StockAlert::installed()) {
            $handle = $request->input('handle');
            $item = $products->find($handle);
            if ($item && $item['sold_out']) {
                $this->subscribe($request, $handle, $item['name']);
            }
        }

        return $this->page('inbox');
    }

    private function subscribe(Request $request, string $handle, string $name): void
    {
        $previous = url()->previous();
        $local = in_array(parse_url($previous, PHP_URL_SCHEME), ['http', 'https'], true)
            && parse_url($previous, PHP_URL_HOST) === $request->getHost()
            && ! str_contains($previous, '\\') && parse_url($previous, PHP_URL_USER) === null;

        $token = Str::random(64);
        $values = [
            'token_hash' => hash('sha256', $token),
            'locale' => Str::limit(app()->getLocale(), 10, ''),
            'page_url' => $local ? $previous : null,
        ];
        $key = ['email' => Str::lower($request->input('email')), 'handle' => $handle];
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

        try {
            $confirm = route('statamic.storefront.stock-alert.confirm', ['token' => $token]);
            Mail::to($alert->email)->send(new StockAlertMail($name, $alert->unsubscribeUrl(), $confirm));
        } catch (Throwable $exception) {
            // Keep the response identical even if the transport rejects this address.
            report($exception);
        }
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
                $query->delete();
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
