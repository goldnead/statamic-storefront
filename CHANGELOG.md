# Changelog

## [Unreleased]

### Fixed

- Ordering again while the first payment was still being delivered could start a second checkout. A payment fulfilled within the last 15 minutes whose goods are still in the cart now counts as in delivery.
- `composer.json` refuses statamic-payments 1.37.0 and 1.37.1, which break the shipping revenue metric in Insights.

## [0.4.4] - 2026-12-25

### Fixed

- A paid order whose delivery failed (a listener of `PaymentPaid` threw) could be ordered and paid a second time from the same cart. Ordering again now delivers the paid order, and no second payment starts. If delivery keeps failing, the checkout refuses. A payment that was refunded in full or charged back does not block the cart.

## [0.4.3] - 2026-12-23

### Fixed

- A buyer who turned back at the provider with the last unit was locked out by their own reservation until that checkout expired (24 hours at Stripe). What their open checkout reserves now stays available in their own cart.
- A buyer who came back after more than five minutes and ordered again could end up with two payable checkouts, or pay a second time when the first payment had not been reported yet. Ordering again now closes the old checkout at the provider first. If it was paid meanwhile, that order is fulfilled and no second payment starts. If the provider keeps it open, the same order leads back to it. While a direct debit is still settling at Stripe, the same goods cannot be ordered again.
- A coupon with one use left no longer disappears from the cart when its buyer turns back at the provider. Needs statamic-offers 1.24.

### Changed

- Requires statamic-payments 1.36, which can close an open checkout.

## [0.4.2] - 2026-12-22

### Fixed

- A buyer who turns back at Mollie or Stripe without paying returns to the checkout page with the cart intact. Before, they landed on the thank-you page, which said the payment was being checked.

### Changed

- Requires statamic-payments 1.35, where Stripe can be switched on with `STATAMIC_PAYMENTS_PROVIDER=stripe`.

## [0.4.1] - 2026-12-22

### Fixed

- Link back-in-stock mails to the requested variant when the page was opened with another one preselected.

## [0.4.0] - 2026-12-22

### Added

- Add Google product and variant JSON-LD, an optional Merchant Center feed at `/shop-feed.xml` and the `storefront:feed-check` command.

### Fixed

- Reject coupon code `0` and check the discounted subtotal when checkout receives `payable_quote`.
- Clean invalid feed characters, link directly to variants and preselect available SKUs. Report missing image files and missing brand context in `feed-check`.
- Limit stock confirmations per address, send them after the response and use the form site's language and trusted URLs. Restrict signups to the current brand.
- Keep stock alerts during temporary catalogue failures and inactivity. Isolate recipient failures and coordinate cancellation and claim recovery with delivery.

- Reuse return receipts on repeated form submissions and limit restocks to recorded sales per payment and SKU.
- Prepare refunds after commit and allow only one confirmation per received return for the matching order and payment.
- Keep withdrawal announcements pending in Payments when return tables are missing.

- Scope Insights shipping revenue and currency choices to visible shop orders. Report average dispatch time in whole seconds and count open shipments at each period end for comparisons.
- Submit packing list IDs in one validated field and keep the selection in the session across the redirect.
- Pack each order independently so a failing event listener cannot interrupt subsequent orders.
- Show the migration notice on order document routes when either order table is missing.

- Show every order status in the All tab. Open still filters to paid and packed orders.

- Queue shipping notices inside each order transaction. Roll back failed updates, continue bulk actions and report the failure count. Dispatch events after commit.
- Limit both order mail jobs to 60 seconds and record suppressed mail as failed without retrying.
- Show available actions on each order row and keep cart cleanup and confirmations running when the orders table is missing.

- Reuse the open checkout across login and return gateway failures as form errors.
- Require the displayed shipping price in `shipping_quote` and ask for review when it changes.
- Preserve later cart additions and retry queued confirmations with a per-payment lock and sent log check.

- Match brand shipping overrides by zone and method handle, ignoring removed methods and obsolete list indexes.
- Limit shipping labels to 191 characters and treat custom labels as plain text. Blank labels fall back to the default.

- Scope cart recovery to the login guard and user ID and rotate the cookie on login.
- Require active physical products or variants from Statamic Products and reject offers and setup fees.
- Reject additions in a different currency and exclude incompatible lines from totals.

### Added

- Apply and remove optional Offers cart coupons with `shop:coupon_form`. Show discounts in cart and checkout data and order confirmations. Calculate free shipping after discounts and exclude price-bound items from the coupon base.
- Add double opt-in back-in-stock alerts for sold-out products and variants with a publishable form, queued notifications and automatic deletion.

- Record partial and full returns on shipped orders, including withdrawal announcements, resellable stock, receipt emails and an optional two-step item refund through Payments.
- Publish the return receipt event to Webhook Manager and report the brand-scoped return rate in Insights.

- Show open shipments, days to ship and shipping revenue in the Shop group when Statamic Insights is installed.
- Print price-free A4 delivery notes and SKU totals for selected or paid orders. Mark paid orders as packed from the packing list.

- Manage physical orders in the Control Panel with a status filter, payment links, tracking details and a history of status changes.
- Queue shipping notices with optional Email Templates support and a Payments log entry. Expose packing and shipping events to Webhook Manager.

- Checkout with separate billing and delivery addresses, pickup, server-side shipping quotes and the `shop:checkout` tag.
- Cart reconciliation and a logged order confirmation on `PaymentPaid`, with optional Email Templates support.

- German and EU shipping rates, discount-aware free shipping, pickup, per-brand overrides and the `shop:shipping_methods` tag.
- Persistent physical product carts, stock validation, login recovery and daily pruning.
- Antlers product and cart tags, variant forms, GPSR details, translated price notes and the `product_handle` fieldtype.
- Initial Statamic 6 addon scaffold with a default cart cookie lifetime of 30 days.
