# Changelog

## [Unreleased]

### Fixed

- Match brand shipping overrides by zone and method handle, ignoring removed methods and obsolete list indexes.
- Limit shipping labels to 191 characters and treat custom labels as plain text. Blank labels fall back to the default.

- Scope cart recovery to the login guard and user ID and rotate the cookie on login.
- Require active physical products or variants from Statamic Products and reject offers and setup fees.
- Reject additions in a different currency and exclude incompatible lines from totals.

### Added

- German and EU shipping rates, discount-aware free shipping, pickup, per-brand overrides and the `shop:shipping_methods` tag.
- Persistent physical product carts, stock validation, login recovery and daily pruning.
- Antlers product and cart tags, variant forms, GPSR details, translated price notes and the `product_handle` fieldtype.
- Initial Statamic 6 addon scaffold with a default cart cookie lifetime of 30 days.
