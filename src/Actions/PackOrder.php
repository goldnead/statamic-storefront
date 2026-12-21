<?php

namespace Goldnead\StatamicStorefront\Actions;

class PackOrder extends OrderAction
{
    protected static function status(): string
    {
        return 'packed';
    }
}
