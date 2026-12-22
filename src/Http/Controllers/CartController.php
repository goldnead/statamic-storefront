<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicStorefront\Support\Cart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CartController
{
    public function __invoke(Request $request, Cart $cart, string $operation): JsonResponse|RedirectResponse
    {
        if ($operation === 'coupon') {
            $code = $request->input('code');
            $cart->applyCoupon(is_string($code) ? $code : '');
        } elseif ($operation === 'coupon.remove') {
            $cart->removeCoupon();
        } else {
            $this->changeLine($request, $cart, $operation);
        }

        return $request->expectsJson() ? response()->json($cart->view()) : back()->with('success', __('storefront::messages.cart.changed'));
    }

    private function changeLine(Request $request, Cart $cart, string $operation): void
    {
        $add = $operation === 'add';
        $data = $request->validate([
            'handle' => ['required', 'string', 'max:191'],
            'quantity' => $operation === 'remove' ? ['exclude'] : [$add ? 'sometimes' : 'required', 'integer', $add ? 'min:1' : 'min:0', 'max:4294967295'],
        ]);
        $cart->change($data['handle'], $operation === 'remove' ? 0 : (int) ($data['quantity'] ?? 1), $add);
    }
}
