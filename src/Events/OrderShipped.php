<?php

namespace Goldnead\StatamicStorefront\Events;

use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;

class OrderShipped
{
    use Dispatchable;

    public function __construct(public readonly Order $order) {}
}
