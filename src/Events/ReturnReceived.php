<?php

namespace Goldnead\StatamicStorefront\Events;

use Goldnead\StatamicStorefront\Models\ShopReturn;
use Illuminate\Foundation\Events\Dispatchable;

class ReturnReceived
{
    use Dispatchable;

    public function __construct(public readonly ShopReturn $return) {}
}
