<?php

namespace Goldnead\StatamicStorefront\Tags;

use Goldnead\StatamicStorefront\Models\StockAlert;
use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Support\Products;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Statamic\Tags\Tags;

class ShopTags extends Tags
{
    protected static $handle = 'shop';

    public function cart()
    {
        return $this->parse(app(Cart::class)->view());
    }

    public function checkout()
    {
        $cart = app(Cart::class);
        $view = $cart->view();
        $old = Arr::only(old(), ['email', 'billing', 'different_shipping', 'shipping', 'shipping_method', 'consent']);
        $country = data_get($old, ! empty($old['different_shipping']) ? 'shipping.country' : 'billing.country')
            ?? data_get($old, 'billing.country')
            ?? $this->params->get('country', 'DE');
        $errors = session('errors')?->all() ?? [];
        try {
            $methods = app(ShippingRates::class)->forCart($cart, is_string($country) ? $country : '');
        } catch (ValidationException $exception) {
            $methods = [];
            $errors = array_unique([...$errors, ...$exception->validator->errors()->all()]);
        }

        return $this->parse($view + [
            'action' => route('statamic.storefront.checkout'),
            'shipping_methods' => $methods ?? [],
            'errors' => array_map(fn ($message) => ['message' => $message], $errors),
            'old' => $old,
            'submit' => __('storefront::messages.checkout.submit'),
            'consent_text' => $view['requires_consent'] ? __('storefront::messages.checkout.consent') : null,
        ]);
    }

    public function cartCount(): int
    {
        return app(Cart::class)->view()['count'];
    }

    public function shippingMethods()
    {
        $methods = app(ShippingRates::class)->forCart(app(Cart::class), (string) $this->params->get('country', ''));

        return $methods ? $this->parseLoop($methods) : $this->parseNoResults();
    }

    public function product()
    {
        $page = app(Products::class)->page((string) $this->params->get('handle'));

        return $page ? $this->parse($page) : $this->parseNoResults();
    }

    public function stockAlertForm(): string
    {
        if (! StockAlert::installed()) {
            return '';
        }

        $handle = (string) $this->params->get('handle', '');
        $page = app(Products::class)->page($handle);
        $variants = array_filter($page['variants'] ?? [], fn ($variant) => $variant['sold_out']);
        if (! $variants && ! ($page['sold_out'] ?? false)) {
            return '';
        }

        return view('statamic-storefront::stock-alert.form', compact('variants', 'handle'))->render();
    }

    public function addForm(): string
    {
        return $this->form('add');
    }

    public function updateForm(): string
    {
        return $this->form('update');
    }

    public function removeForm(): string
    {
        return $this->form('remove');
    }

    private function form(string $action): string
    {
        $handle = (string) $this->params->get('handle');
        $field = '<input type="hidden" name="handle" value="'.e($handle).'">';
        if ($action === 'add') {
            $page = app(Products::class)->page($handle);
            if (! $page) {
                return '';
            }
            if ($page['variants']) {
                $field = '<select required name="handle" aria-label="'.e(__('storefront::messages.variant')).'">';
                foreach ($page['variants'] as $variant) {
                    $field .= '<option value="'.e($variant['sku']).'"'.($variant['sold_out'] ? ' disabled' : '').'>'.e($variant['label'].' ('.$variant['amount'].')').'</option>';
                }
                $field .= '</select>';
            }
        }

        $body = $this->parse();
        if (trim((string) $body) === '') {
            $body = $action === 'update' ? '<input type="number" min="0" name="quantity" required aria-label="'.e(__('storefront::messages.quantity')).'">' : '';
            $body .= '<button type="submit">'.e(__('storefront::messages.cart.'.$action)).'</button>';
        }

        return '<form method="post" action="'.e(route('statamic.storefront.cart.'.$action)).'">'.csrf_field().$field.$body.'</form>';
    }
}
