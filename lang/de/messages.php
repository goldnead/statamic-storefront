<?php

return [
    'addon_name' => 'Statamic Storefront',
    'price_note' => 'inkl. MwSt., zzgl. Versandkosten',
    'product_handle' => 'Produkt',
    'variant' => 'Variante',
    'quantity' => 'Menge',
    'prune' => 'Abgelaufene Warenkörbe löschen',
    'shipping' => [
        'country_not_served' => 'Wir liefern leider nicht nach :country.',
        'invalid_method' => 'Diese Versandart ist nicht verfügbar.',
        'standard' => 'Standardversand',
        'pickup' => 'Abholung',
        'permission' => 'Versandarten verwalten',
        'de' => 'Deutschland (:method)',
        'eu' => 'Übrige EU (:method)',
        'fields' => [
            'label' => ['label' => 'Bezeichnung', 'description' => 'Reiner Text für den Shop. Leer lassen für die Standardbezeichnung.'],
            'amount_cent' => ['label' => 'Pauschale in Cent', 'description' => 'Dieser Betrag gilt pro Bestellung.'],
            'free_from_cent' => ['label' => 'Versandfrei ab (Cent)', 'description' => 'Es zählt der Warenwert nach Rabatt. Leer lassen für eine feste Pauschale.'],
            'pickup' => ['label' => 'Abholung', 'description' => 'Bei Abholung entfällt die Lieferanschrift.'],
        ],
    ],
    'cart' => [
        'add' => 'In den Warenkorb',
        'update' => 'Aktualisieren',
        'remove' => 'Entfernen',
        'changed' => 'Warenkorb aktualisiert.',
        'currency_mismatch' => 'Alle Produkte im Warenkorb müssen dieselbe Währung haben.',
        'invalid' => 'Dieses Produkt ist nicht verfügbar.',
        'not_enough_stock' => 'Nur :available Stück verfügbar.',
        'maximum' => 'Maximal :max Stück pro Position.',
    ],
];
