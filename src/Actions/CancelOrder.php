<?php

namespace Goldnead\StatamicStorefront\Actions;

class CancelOrder extends OrderAction
{
    protected $dangerous = true;

    protected static function status(): string
    {
        return 'cancelled';
    }
}
