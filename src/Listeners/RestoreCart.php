<?php

namespace Goldnead\StatamicStorefront\Listeners;

use Goldnead\StatamicStorefront\Support\Cart;
use Illuminate\Auth\Events\Login;

class RestoreCart
{
    public function handle(Login $event): void
    {
        app(Cart::class)->login((string) $event->user->getAuthIdentifier(), $event->guard);
    }
}
