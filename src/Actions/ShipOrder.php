<?php

namespace Goldnead\StatamicStorefront\Actions;

use Goldnead\StatamicStorefront\Models\Order;

class ShipOrder extends OrderAction
{
    protected function fieldItems()
    {
        $fields = [];
        foreach (Order::SHIPPING_RULES as $field => $rules) {
            $fields[$field] = [
                'type' => 'text',
                'display' => __('storefront::orders.'.$field),
                'validate' => $rules,
            ];
        }

        return $fields;
    }

    protected static function status(): string
    {
        return 'shipped';
    }
}
