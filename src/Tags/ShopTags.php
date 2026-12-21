<?php

namespace Goldnead\StatamicStorefront\Tags;

use Goldnead\StatamicStorefront\Support\Cart;
use Goldnead\StatamicStorefront\Support\Products;
use Goldnead\StatamicStorefront\Support\ShippingRates;
use Statamic\Tags\Tags;

class ShopTags extends Tags
{
    protected static $handle = 'shop';

    public function cart()
    {
        return $this->parse(app(Cart::class)->view());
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
