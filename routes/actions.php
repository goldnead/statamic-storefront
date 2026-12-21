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

Route::post('checkout', CheckoutController::class)
    ->middleware('throttle:30,1')
    ->name('storefront.checkout');
