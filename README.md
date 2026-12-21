<!-- statamic:hide -->
# Statamic Storefront
<!-- /statamic:hide -->

Build physical product pages and a persistent cart with Antlers. Products supplies
stock and variants. Payments supplies current catalogue prices. Adding an item
does not reserve stock or start checkout.

## Installation

Requires PHP 8.2+, Statamic 6, [Payments](https://github.com/goldnead/statamic-payments)
^1.34 and [Products](https://github.com/goldnead/statamic-products) ^1.20.1.

```sh
composer require goldnead/statamic-storefront
php8.3 artisan migrate
```

Run Laravel's scheduler to prune expired carts daily. The command can also be
run manually with `php8.3 artisan storefront:prune-carts`. Enable foreign keys
on SQLite so deleting carts also deletes their lines.

## Configuration

| Key | Default | Purpose |
| --- | --- | --- |
| `storefront.cart.lifetime_days` | 30 | Cookie and database lifetime, renewed on each change |
| `storefront.cart.max_quantity` | 99 | Maximum combined quantity per handle |
| `storefront.shipping_page_url` | null | Optional link for the translated price note |

The `storefront_cart` cookie identifies the browser cart. Login attaches a guest
cart to the user. If the browser cart is missing or belongs to someone else,
login restores the latest live cart for the same guard and user ID, if any.
Login always rotates the selected cart's token, invalidating the old cookie.
Logout keeps the cookie. Carts are shared across sites using the same cookie
and database. Each cart accepts one currency. If a price changes currency,
lines differing from the first available line appear under `unavailable`.

## Product page

Use a product handle for the page. The form submits the selected SKU for
products with variants. Sold-out options are disabled. The displayed parent
price is the lowest listed variant price.

```antlers
{{ shop:product handle="shirt" }}
    <h1>{{ name }}</h1>
    <p>{{ amount }} {{ price_note }}</p>
    {{ variants }}
        <p>{{ label }} · {{ amount }} {{ if sold_out }}Sold out{{ /if }}</p>
    {{ /variants }}
    {{ if !sold_out }}
        {{ shop:add_form :handle="handle" }}
            <input name="quantity" type="number" min="1" value="1">
            <button type="submit">Add to cart</button>
        {{ /shop:add_form }}
    {{ /if }}
    <address>{{ gpsr:manufacturer }} {{ gpsr:address }} {{ gpsr:email }}</address>
{{ /shop:product }}
```

Add the `product_handle` fieldtype to an entry blueprint to select an active
physical product. It stores a string. A field named `merch` exposes the same
data through `{{ merch }}{{ name }} {{ amount }}{{ /merch }}`.

## Cart and forms

Keep personalized cart data and CSRF forms out of shared static caches.

```antlers
{{ shop:cart_count }}
{{ shop:cart }}
    {{ lines }}
        <p>{{ name }} × {{ quantity }} @ {{ unit_amount }} = {{ line_amount }}</p>
        {{ shop:update_form :handle="handle" }}
            <input type="number" name="quantity" min="0" value="{{ quantity }}">
            <button type="submit">Update</button>
        {{ /shop:update_form }}
        {{ shop:remove_form :handle="handle" }}
    {{ /lines }}
    <p>{{ total_amount }}</p>
    {{ unavailable }}<p>Unavailable: {{ value }}</p>{{ /unavailable }}
{{ /shop:cart }}
{{ shop:add_form handle="cd" }}
```

Single form tags include a translated submit button. Paired forms accept custom
contents. Each form includes a CSRF token and a handle field. Add defaults to
one unit. Updating to zero removes the line.

POST to `/!/storefront/cart/add`, `/!/storefront/cart/update` or
`/!/storefront/cart/remove` with `handle` and, where applicable, `quantity`.
Browser requests redirect back with a `success` flash or Laravel validation
errors. Send `Accept: application/json` to receive the cart or a 422 validation
response. The cart includes `lines`, `count` (units), `total_amount_cent`,
`total_amount` and `unavailable` (handles retained but excluded from totals).
Each line includes `handle`, `name`, `quantity`, `currency`, `unit_amount_cent`,
`line_amount_cent`, formatted amounts and `available` (null for unlimited stock).

## Shipping methods

Use a two-letter ISO country code to show rates for the current physical cart.

```antlers
{{ shop:shipping_methods country="DE" }}
    <p data-method="{{ handle }}">{{ label }} {{ amount }}</p>
{{ /shop:shipping_methods }}
```

Each row also exposes `free` and `pickup` as booleans. The tag uses the current
cart total before any external discount. It returns no rows for an empty cart.

Configure `shipping.zones` in `config/storefront.php`. Germany (`de`) defaults to
490 cents for `standard`, free from 5000 cents, plus free `pickup` without a
shipping address. The other 26 EU countries (`eu`) default to 990 cents for
`standard` with no threshold. Review these rates for your shop's currency.
Each zone contains a list of methods with a unique `handle`, a plain-text `label`, `amount_cent`, nullable `free_from_cent` and boolean `pickup`.
Pickup is only available in Germany.

With Brand Context, users with `manage storefront settings` can override labels,
prices, thresholds and German pickup flags per brand. Overrides follow the zone
and handle, e.g. `shipping.by_handle.de.standard.amount_cent`. Reordering the
list is safe. Removed handles and old numeric override paths are ignored.
Labels are limited to 191 characters. Blank labels use the translated default
for `standard` and `pickup`, or the handle for custom methods.
Without Brand Context the config file supplies all values.

Resolve `Goldnead\StatamicStorefront\Support\ShippingRates` from the container.
Call `$rates->methods($country)` for the zone defaults with a null formatted `amount`.
Call `$rates->quote($cart, $country, $method, $discountCent)` with a server-side
discount (default zero) to obtain a Payments `Shipping` value. Shipping is free
when the discounted subtotal reaches the threshold. No physical lines means
`null` before country or method validation. Unsupported countries and unknown
methods raise a Laravel `ValidationException`.

## Development

Run `php8.3 -d memory_limit=-1 vendor/bin/phpunit` with SQLite enabled.
The suite uses an in-memory database and requires no payment credentials.
