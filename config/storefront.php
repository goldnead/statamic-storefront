<?php

return [
    'shop_name' => null,
    'catalogue' => [
        'collection' => null,
        'product_field' => 'product',
        'images_field' => 'images',
        'images_disk' => 'public',
        'description_field' => 'description',
        'brand' => null,
    ],
    'feed' => ['enabled' => false],
    // Retained for callers of the scaffold config. The cart reads cart.lifetime_days.
    'cart_lifetime_days' => 30,
    'cart' => [
        'lifetime_days' => 30,
        'max_quantity' => 99,
    ],
    'shipping' => [
        'zones' => [
            'de' => [
                ['handle' => 'standard', 'label' => '', 'amount_cent' => 490, 'free_from_cent' => 5000, 'pickup' => false],
                ['handle' => 'pickup', 'label' => '', 'amount_cent' => 0, 'free_from_cent' => null, 'pickup' => true],
            ],
            'eu' => [
                ['handle' => 'standard', 'label' => '', 'amount_cent' => 990, 'free_from_cent' => null, 'pickup' => false],
            ],
        ],
    ],
    'shipping_page_url' => null,
];
