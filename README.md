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

## Google

Set `storefront.catalogue.collection` to the handle of a routed collection.
Leave it null to disable both outputs. Publish one entry per product and site.
The default fields are `product` (parent handle), `images` (Statamic assets or
paths on the public disk) and `description` (plain text or HTML string).
Override them with `catalogue.product_field`, `catalogue.images_field`,
`catalogue.images_disk` and `catalogue.description_field` in storefront.php.
The brand falls back from `catalogue.brand` to `shop_name` to the current site name.

Place `{{ shop:structured_data handle="shirt" }}` once on the product page.
Use `preorder="true"` for preorders. The tag also supports downloads.
A single DE shipping method named `standard` supplies the shipping cost for
one unit, including its free shipping threshold. Pickup is excluded.

Enable `storefront.feed.enabled` to expose `GET /shop-feed.xml`. Run
`php8.3 artisan storefront:feed-check` in the intended site and brand context
to list omissions without using the cache. The command also checks image files on
the configured disk and in asset containers. It skips external URLs. It exits
with 1 for omissions, missing files or a missing current brand in multi-brand
mode. Feed requests do not check file existence.
The feed includes active physical goods with a published page and public
image URL, including sold-out SKUs. The cache lasts five minutes per site,
brand mode and reader ID. Products' `forBrand()` uses Payments'
`Brands::only()` with `Brands::readerId()`. Configure Brand Context to select
the site's brand. Multi-brand installations without a current brand return
no products, including in the console. The display brand does not select rows.

Before submission, check the [Merchant Center specification](https://support.google.com/merchants/answer/7052112?hl=en).
Supply descriptions and verify that `identifier_exists=no` applies to your
goods. Products with assigned identifiers need their actual identifiers.
Feed links and JSON-LD offer URLs include `variant=<sku>` for each variant.
`{{ shop:add_form }}` preselects the requested SKU when it belongs to the
product and is in stock. Your site must display the selected variant's price
on arrival and update it when the selection changes. See
[Google's variant guidelines](https://developers.google.com/search/docs/appearance/structured-data/product-variants).

## Back in stock

Run the migrations and place the tag on a product page outside any other form
or shared static cache.

```antlers
{{ shop:stock_alert_form handle="shirt" }}
```

Use a product handle or an individual SKU. The form only lists sold-out
variants. It disappears when nothing is sold out or the alerts table is missing.
The POST action at `/!/storefront/stock-alert` accepts `email`, `handle`, a CSRF
token, the hidden `site` handle and an empty `website` honeypot. Missing or
unknown handles for the site fall back to the default site. The site supplies
the language and absolute base URL for emails. Set `APP_URL` for relative
site URLs. Only products visible to the current brand can receive signups.
Confirmation emails run after the response, up to three per hour per address
across all products. The action allows five requests per minute and
shows the same inbox message for new and existing requests. Only a same-origin
previous URL can become the product link in the notification.

One address can subscribe once per handle across the installation. After ten
minutes a repeat request can replace an unconfirmed link. Confirmation and
cancellation links open a page where the recipient must press a button.
The confirmation email also includes the cancellation link for later use.

Run Laravel's scheduler and a queue worker for asynchronous queues. Every ten
minutes `storefront:send-stock-alerts` checks availability and queues confirmed
alerts. The worker checks stock again and deletes each subscription after
delivery. The cancellation link then reports that the subscription has ended.
Claims older than one hour are retried once the delivery lock is free.
Temporary catalogue failures and inactive products keep their subscriptions. A crash between delivery and deletion
can result in a duplicate. Daily `storefront:prune-carts` removes unconfirmed
requests after seven days and confirmed requests after twelve months.

Publish the form, link pages and email with
`php8.3 artisan vendor:publish --tag=storefront-stock-alert-views`.
Edit `form.blade.php`, `page.blade.php` and `mail.blade.php` under
`resources/views/vendor/statamic-storefront/stock-alert/`. Keep the POST forms,
CSRF fields and signed query string intact.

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

## Coupons

Install and enable `goldnead/statamic-offers` ^1.23 and run `php8.3 artisan migrate`
for both addons. Create a coupon with cart scope and no offer restrictions.
Without Offers or the nullable `storefront_carts.coupon_code` column, applying
a code fails and ordinary checkout remains available.

Place the form outside other forms on an uncached cart or checkout page.

```antlers
{{ shop:coupon_form }}
{{ shop:cart }}
    {{ if discount_cent }}<p>Discount: -{{ discount }}</p>{{ /if }}
    <p>Merchandise after discount: {{ payable }}</p>
{{ /shop:cart }}
```

The form shows a code input or the stored code and a remove button. Use
`{{ shop:coupon_form }}...{{ /shop:coupon_form }}` to replace the contents.
The wrapper supplies the action and CSRF token. Render `coupon_error` and
`coupon` with the `entities` modifier and include an input named `code` only
when no code is set.

POST `code` to `/!/storefront/cart/coupon` (10 attempts per minute) or POST
to `/!/storefront/cart/coupon/remove` (30 per minute). Responses follow the
cart routes above. Empty codes and `0` are rejected. All rejected codes share the validation key `coupon`
and message. A rejected replacement leaves the current code in place.

Cart JSON, `shop:cart` and `shop:checkout` expose the stored `coupon` or null,
`coupon_invalid`, `discount_cent`, `discount`, `payable_cent` and `payable`.
The original `total_amount_cent` and `total_amount` remain before discount.
Only the code persists. Each view recalculates the discount, excluding
`price_bound` lines and shipping. Checkout stops if the code becomes invalid.
Remove it and review the new total before resubmitting.

Offers claims a use when Payments creates the payment and releases it on
payment failure. A restored cart retains its code. Successful payment removes
the applied code from any remaining cart. A fully covered order with free
shipping completes immediately. Otherwise Payments charges the remaining amount.

## Shipping methods

Use a two-letter ISO country code to show rates for the current physical cart.

```antlers
{{ shop:shipping_methods country="DE" }}
    <p data-method="{{ handle }}">{{ label }} {{ amount }}</p>
{{ /shop:shipping_methods }}
```

Each row also exposes `free` and `pickup` as booleans. The tag uses the current
cart total after the coupon discount. It returns no rows for an empty cart.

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
discount (null or omitted uses the cart discount) to obtain a Payments `Shipping` value. Shipping is free
when the discounted subtotal reaches the threshold. No physical lines means
`null` before country or method validation. Unsupported countries and unknown
methods raise a Laravel `ValidationException`.

## Checkout and order confirmation

Use the `shop:checkout` pair on an uncached page. It exposes the cart data,
`action`, `shipping_methods`, `errors`, `old`, `requires_consent`, `consent_text`
and the translated `submit` label. The initial `country` defaults to DE. Old
address fields take precedence after validation. Escape customer input and
configured shipping labels when rendering them.

This example uses one address for billing and delivery.

```antlers
{{ shop:checkout country="DE" }}
    {{ errors }}<p role="alert">{{ message | entities }}</p>{{ /errors }}
    {{ lines }}<p>{{ quantity }} × {{ name | entities }} {{ line_amount }}</p>{{ /lines }}
    <form method="post" action="{{ action }}"
        onsubmit="this.elements.shipping_quote.value = this.querySelector('input[name=shipping_method]:checked').dataset.cent">
        {{ csrf_field }}
        <input type="hidden" name="shipping_quote">
        <input type="hidden" name="payable_quote" value="{{ payable_cent }}">
        <label>Email <input type="email" name="email" value="{{ old:email | entities }}" required></label>
        <label>Name <input name="billing[name]" value="{{ old:billing:name | entities }}" required></label>
        <label>Street <input name="billing[line1]" value="{{ old:billing:line1 | entities }}" required></label>
        <label>Postal code <input name="billing[postal_code]" value="{{ old:billing:postal_code | entities }}" required></label>
        <label>City <input name="billing[city]" value="{{ old:billing:city | entities }}" required></label>
        <label>Country <input name="billing[country]" value="{{ old:billing:country | entities }}" maxlength="2" required></label>
        {{ shipping_methods }}
            <label><input type="radio" name="shipping_method" value="{{ handle | entities }}" data-cent="{{ amount_cent }}" required
                {{ if old:shipping_method == handle }}checked{{ /if }}> {{ label | entities }} {{ amount }}</label>
        {{ /shipping_methods }}
        {{ if requires_consent }}
            <label><input type="checkbox" name="consent" value="1" required> {{ consent_text }}</label>
        {{ /if }}
        <button type="submit">{{ submit }}</button>
    </form>
{{ /shop:checkout }}
```

For separate delivery, submit `different_shipping=1` and the same fields under
`shipping[...]`. Both addresses accept `name`, `company`, `line1`, `line2`,
`postal_code`, `city` and a two-letter `country`. Provide a name or company.
The second street line is optional. Pickup ignores delivery fields. Submit the displayed price of the
selected method in cents as `shipping_quote` (the example uses JavaScript).
If the server calculates a different price, the form shows the new rates
for the submitted destination. The customer must submit again before
`/!/storefront/checkout` redirects to Payments.
We recommend sending `payable_quote` with the displayed merchandise subtotal
in cents after discounts and before shipping. If the subtotal has changed,
for example after removing a coupon in another tab, checkout returns a
`payable_quote` error. Omitting the field skips this check.

Use nonnumeric product handles and SKUs for the Payments quantity map.

Only physical products can currently enter the cart. The consent fields
remain empty for those orders. The checkout uses a cache lock per cart.
Use a shared lock-capable cache across application servers.

Starting the checkout reserves the goods. A buyer who turns back without paying
still sees them as available, other buyers do not. When the same cart is
ordered again, Payments closes the earlier checkout first. If it was paid
meanwhile, no second payment starts. Stripe closes any open checkout. Mollie
only cancels some payment methods. If a checkout stays open, the same order
leads back to it. A changed order gets a new payment if there is enough stock,
otherwise the form shows an error. While a direct debit is still settling at
Stripe, the same goods cannot be ordered again.

On `PaymentPaid`, Storefront subtracts the ordered quantities once and
queues the confirmation. Run an asynchronous Laravel queue worker for up to
five attempts. The sync driver runs once without automatic retries.
A recorded sent confirmation prevents further sends. The payment log kind and optional
Email Templates slug are `storefront_order_confirmation`. Keep `{{ items }}`
(including shipping and any discount line), `{{ address }}` (or pickup) and `{{ total }}` in custom
templates. The fallback Blade view is `statamic-storefront::mail.order`.

## Orders in the Control Panel

Run `php8.3 artisan migrate` and grant staff `manage storefront orders` alongside
CP access. Open **Utilities → Orders** at `/cp/utilities/orders`. **All** includes every
status, including shipped and cancelled orders. Choose **Open** to see only
paid and packed orders. Search by buyer name, email or tracking number.
The payment link opens the detail page in Payments, which requires its own access.

On `PaymentPaid`, each Storefront payment with physical cart items creates one
order. A shipping fee alone does not count. Existing payments are not backfilled.
The CP uses the payment's brand. Each change records the old status, new status,
actor and time in `shop_order_events`.

| Current status | Available actions |
| --- | --- |
| Paid | Packed, Shipped, Cancelled |
| Packed | Shipped, Cancelled |
| Shipped or Partially returned | Record return |
| Returned or Cancelled | None |

Cancellation only changes order status. Issue refunds separately in Payments.
When shipping, optionally enter a carrier, tracking number and HTTP or HTTPS URL.
A bulk action applies the same details to every selected order.

Shipping queues a notice in the checkout language. The job checks the payment
log under a per-payment lock before sending. The log kind and optional Email
Templates slug are `storefront_shipping_notice`. Templates receive `{{ items }}`,
`{{ carrier }}`, `{{ tracking_number }}` and `{{ tracking_url }}`. Without a
template, the mail uses `statamic-storefront::mail.shipping`. As with confirmations,
a crash between transport acceptance and logging can leave delivery unrecorded.
Check the transport before manually replaying a job with no sent record.

Listen for `Goldnead\StatamicStorefront\Events\OrderPacked` and
`Goldnead\StatamicStorefront\Events\OrderShipped` after commit. Both expose
`$event->order`. Webhook Manager registers `storefront.order_packed` and
`storefront.order_shipped` when installed.

### Returns

Run the migrations for `shop_returns` and `shop_return_lines`. Until then the
return action stays hidden and shipping remains available. A confirmed Payments
withdrawal announces a return once for a shipped or partially returned order.

In **Utilities → Orders**, choose **Record return** from the row menu. This
requires `manage storefront orders`. Enter quantities for physical items,
mark resellable goods and optionally add an internal note. **Confirm receipt**
rechecks remaining quantities under an order lock and uses the oldest open
announcement or creates a new return. The order becomes `partially_returned`
or `returned`. Repeating a submission with the same form UUID reuses the receipt.
After commit, resellable quantities are capped at the stock actually deducted
for that payment and SKU, less earlier restocks. Each line records the quantity
restocked. Zero means no movement and null means processing is incomplete.
Check the application log for failed restocks. Damaged goods remain recorded
in the return lines without a stock movement.

Refund preparation is on by default. Review the amount and choose **Issue
refund** to submit only those items and quantities to Payments. Shipping costs
can be refunded manually in Payments. A failed preview or refund leaves the
receipt intact. Check Payments before retrying. Invoices processes the
itemized refund through the existing Payments event.

Each receipt queues a notice in the checkout language. The Payments log uses
`storefront_return_received` with the return ID as reference to deduplicate
retries. The optional Email Templates slug is the same and receives
`{{ items }}`. The `Goldnead\StatamicStorefront\Events\ReturnReceived` event
exposes `$event->return`. Webhook Manager registers `storefront.return_received`.

#### Known limits for return notices

A crash after SMTP accepts a message but before the log entry is saved can
cause duplicate mail on retry. If queue submission fails, the error is
reported and the receipt stays saved. No job is queued for automatic retry.

### Delivery notes and packing lists

In **Utilities → Orders**, choose **Delivery note** from a row menu to open
a printable A4 page in a new tab. Set `storefront.shop_name` to override the
sender name from `app.name`. The note uses the shipping address saved with the
payment, falling back to the billing name and email. It shows the order number,
date, physical items, variants, SKUs and quantities. Prices and fees are omitted.

Select rows and use **Packing list** in the header to print exactly those
orders across statuses. **Packing list (all paid orders)** always lists all
paid orders for the current brand. Each SKU shows its total quantity and
distinct order count, followed by a list of order numbers and buyers.

Use **Print** for either document. **Mark all as packed** records the change
for listed orders still paid and skips the rest. The same selection reopens
with the number changed. Printing alone leaves statuses unchanged.

## Shipping metrics in Insights

With Statamic Insights installed, the **Shop** group offers four metrics.

- **Open shipments** (`shop.open_shipments`) counts orders paid by the end of the period and still awaiting shipment then. Cancellations take effect at the recorded order event. This snapshot has no time series.
- **Days to ship** (`shop.days_to_ship`) averages elapsed time for orders shipped during the selected period, rounded to whole seconds. The clock starts at payment or, if that timestamp is missing, at order creation. An empty period has no average.
- **Shipping revenue** (`shop.shipping_revenue`) sums shipping lines for payments marked `paid` during the selected period with a matching, non-cancelled order. It uses the selected currency or the Payments default and reports amounts in minor units.
- **Return rate** (`shop.return_rate`) is the percentage of orders shipped in the period with at least one received return, even if it arrived later. Each order counts once. Buckets use the shipment date. A period without shipments has no rate.

All four metrics and the currency selector follow the CP order listing’s brand scope. Insights is optional. If the orders migration is pending, the metrics report themselves unavailable and return zero when queried directly.

## Development

Run `php8.3 -d memory_limit=-1 vendor/bin/phpunit` with SQLite enabled.
The suite uses an in-memory database and requires no payment credentials.

After Composer installation, run `npm ci && npm run build` with Node 22 to rebuild the Control Panel bundle in `dist/build`.

## Known limitations

- The feed uses the root route `/shop-feed.xml`. Path-based multisite URLs
  such as `/de/shop-feed.xml` are unsupported.
- If an administrator deletes a coupon or changes its scope in the same
  second that Payments creates the payment, the applied discount and the
  recorded coupon use may disagree.
