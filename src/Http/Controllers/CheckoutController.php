<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\CheckoutGuard;
use Goldnead\StatamicPayments\Support\Discount;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Support\Products;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class CheckoutController
{
    public function __invoke(Request $request, Cart $cart, ShippingRates $rates, Checkout $checkout): RedirectResponse
    {
        $response = Cache::lock('storefront:checkout:'.$cart->currentId(), 30)
            ->get(fn () => $this->start($request, $cart, $rates, $checkout));

        if (! $response) {
            throw ValidationException::withMessages(['checkout' => __('storefront::messages.checkout.busy')]);
        }

        return $response;
    }

    private function start(Request $request, Cart $cart, ShippingRates $rates, Checkout $checkout): RedirectResponse
    {
        $id = $cart->currentId();
        if ($id) {
            // Before the cart is checked: the paid goods may have been the last ones.
            $this->deliverPaid($cart, $id);
        }
        $view = $cart->view();
        if ($view['coupon_invalid']) {
            throw ValidationException::withMessages(['coupon' => __('storefront::messages.coupon.expired')]);
        }
        $products = array_column($view['lines'], 'quantity', 'handle');
        // Payments interprets any integer key as a list index, not a handle.
        if (! $id || ! $products || $view['unavailable'] || array_filter(array_keys($products), 'is_int') !== []) {
            throw ValidationException::withMessages(['checkout' => __('storefront::messages.checkout.check_cart')]);
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'different_shipping' => ['sometimes', 'boolean'],
            'shipping_method' => ['required', 'string', 'max:191'],
            'payable_quote' => ['sometimes', 'required', 'integer', 'min:0'],
            'shipping_quote' => ['required', 'integer', 'min:0'],
            'consent' => $view['requires_consent'] ? ['required', 'boolean', 'accepted'] : ['sometimes', 'boolean'],
        ] + $this->addressRules('billing'));

        if (isset($data['payable_quote']) && (int) $data['payable_quote'] !== $view['payable_cent']) {
            throw ValidationException::withMessages(['payable_quote' => __('storefront::messages.checkout.payable_changed', [
                'amount' => $view['payable'],
            ])]);
        }

        $billing = $data['billing'];
        $billing['country'] = strtoupper($billing['country']);
        $method = $data['shipping_method'];
        $address = $billing;

        // Only German rates can be configured for collection. Ignore stale delivery inputs there.
        $pickup = $billing['country'] === 'DE'
            && (collect($rates->methods('DE'))->firstWhere('handle', $method)['pickup'] ?? false);
        if (! $pickup && $request->boolean('different_shipping')) {
            $address = $request->validate($this->addressRules('shipping'))['shipping'];
        }

        $shipping = $rates->quote($cart, $address['country'], $method, $view['discount_cent']);
        if (! $shipping || $cart->view() !== $view) {
            throw ValidationException::withMessages(['checkout' => __('storefront::messages.checkout.check_cart')]);
        }

        if ($shipping->amountCent !== (int) $data['shipping_quote']) {
            throw ValidationException::withMessages(['shipping_quote' => __('storefront::messages.checkout.shipping_changed', [
                'amount' => Products::format($shipping->amountCent, $view['lines'][0]['currency']),
            ])]);
        }

        $buyer = ['email' => $data['email'], 'name' => $billing['name'] ?? $billing['company'], 'country' => $billing['country']];
        $details = ['meta' => [
            'address' => $billing,
            'storefront_cart_lines' => $products,
            'storefront_cart_id' => $id,
            'storefront_locale' => app()->getLocale(),
        ]];
        if ($shipping->requiresAddress) {
            $details['shipping_address'] = $address;
        }
        if ($view['requires_consent']) {
            $details['consent_at'] = now();
            $details['consent_text'] = __('storefront::messages.checkout.consent');
        }

        $discount = $view['coupon'] === null ? null
            : new Discount($view['coupon'], $view['discount_cent'], __('storefront::messages.coupon.discount'));

        try {
            // Turning back at the provider leads here again, with the cart as it was.
            $result = $checkout->start($products, $buyer, discount: $discount, details: $details, shipping: $shipping, cancelUrl: url()->previous(), replaces: $cart->unpaid($id));
        } catch (InvalidArgumentException $exception) {
            report($exception);
            $result = null;
        } catch (Throwable $exception) {
            // Offers can reject the last use in a Payment::created listener.
            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            report($exception);
            throw ValidationException::withMessages(['checkout' => __('storefront::messages.checkout.unavailable')]);
        }
        if (! $result) {
            throw ValidationException::withMessages(['checkout' => $checkout->refusal() ?? __('storefront::messages.checkout.refused')]);
        }

        return redirect()->away($result->checkoutUrl);
    }

    /** An order that was paid but not delivered is delivered now. Nobody pays for it twice. */
    private function deliverPaid(Cart $cart, int $id): void
    {
        foreach ($cart->undelivered($id) as $payment) {
            try {
                app()->makeWith(Fulfilment::class, ['gateway' => app(Gateways::class)->for($payment)])
                    ->onlyFulfil()->handle((string) $payment->provider_id);
            } catch (Throwable $exception) {
                report($exception);
                throw ValidationException::withMessages(['checkout' => __('storefront::messages.checkout.unavailable')]);
            }

            if ($payment->refresh()->isPaid()) {
                throw ValidationException::withMessages(['checkout' => $payment->fulfilled_at
                    ? CheckoutGuard::message('already_paid')
                    : __('storefront::messages.checkout.unavailable')]);
            }
        }
    }

    private function addressRules(string $key): array
    {
        $text = ['string', 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}]/u'];

        return [
            $key => ['required', 'array:name,company,line1,line2,postal_code,city,country'],
            "$key.name" => ["required_without:$key.company", 'nullable', ...$text, 'max:100'],
            "$key.company" => ["required_without:$key.name", 'nullable', ...$text, 'max:100'],
            "$key.line1" => ['required', ...$text, 'max:191'],
            "$key.line2" => ['nullable', ...$text, 'max:191'],
            "$key.postal_code" => ['required', ...$text, 'max:20'],
            "$key.city" => ['required', ...$text, 'max:100'],
            "$key.country" => ['required', 'string', 'regex:/^[a-zA-Z]{2}$/D'],
        ];
    }
}
