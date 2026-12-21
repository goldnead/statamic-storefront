<?php

return [
    'addon_name' => 'Statamic Storefront',
    'price_note' => 'incl. VAT, plus shipping',
    'product_handle' => 'Product',
    'variant' => 'Variant',
    'quantity' => 'Quantity',
    'prune' => 'Delete expired carts',
    'shipping' => [
        'country_not_served' => 'Unfortunately, we do not ship to :country.',
        'invalid_method' => 'This shipping method is unavailable.',
        'standard' => 'Standard shipping',
        'pickup' => 'Pickup',
        'permission' => 'Manage shipping methods',
        'de' => 'Germany (:method)',
        'eu' => 'Rest of the EU (:method)',
        'fields' => [
            'label' => ['label' => 'Name', 'description' => 'Plain text for the shop. Leave blank for the default name.'],
            'amount_cent' => ['label' => 'Flat rate in cents', 'description' => 'This amount applies per order.'],
            'free_from_cent' => ['label' => 'Free shipping from (cents)', 'description' => 'Based on the subtotal after discounts. Leave blank for a fixed rate.'],
            'pickup' => ['label' => 'Pickup', 'description' => 'Pickup does not require a shipping address.'],
        ],
    ],
    'cart' => [
        'add' => 'Add to cart',
        'update' => 'Update',
        'remove' => 'Remove',
        'changed' => 'Cart updated.',
        'currency_mismatch' => 'All products in the cart must use the same currency.',
        'invalid' => 'This product is unavailable.',
        'not_enough_stock' => 'Only :available units available.',
        'maximum' => 'Maximum :max units per line.',
    ],
];
