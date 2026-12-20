# Changelog

## [Unreleased]

### Fixed

- Scope cart recovery to the login guard and user ID and rotate the cookie on login.
- Require active physical products or variants from Statamic Products and reject offers and setup fees.
- Reject additions in a different currency and exclude incompatible lines from totals.

### Added

- Persistent physical product carts, stock validation, login recovery and daily pruning.
- Antlers product and cart tags, variant forms, GPSR details, translated price notes and the `product_handle` fieldtype.
- Initial Statamic 6 addon scaffold with a default cart cookie lifetime of 30 days.
