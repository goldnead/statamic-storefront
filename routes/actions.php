<?php

use Goldnead\StatamicStorefront\Http\Controllers\CartController;
use Goldnead\StatamicStorefront\Http\Controllers\CheckoutController;
use Illuminate\Support\Facades\Route;

foreach (['add', 'update', 'remove'] as $action) {
    Route::post('cart/'.$action, CartController::class)
        ->defaults('operation', $action)
        ->middleware('throttle:30,1')
        ->name('storefront.cart.'.$action);
}

Route::post('cart/coupon', CartController::class)
    ->defaults('operation', 'coupon')
    ->middleware('throttle:10,1,storefront-coupon')
    ->name('storefront.cart.coupon');

Route::post('cart/coupon/remove', CartController::class)
    ->defaults('operation', 'coupon.remove')
    ->middleware('throttle:30,1')
    ->name('storefront.cart.coupon.remove');

Route::post('checkout', CheckoutController::class)
    ->middleware('throttle:30,1')
    ->name('storefront.checkout');
