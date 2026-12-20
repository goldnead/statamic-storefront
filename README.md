<!-- statamic:hide -->
# Statamic Storefront
<!-- /statamic:hide -->

Statamic Storefront will let customers buy physical and digital products in one cart.
Planned features include a multi-product cart, shipping methods by zone, checkout
and order management. This initial scaffold only loads the addon and its configuration.

## Requirements

PHP 8.2+, Statamic 6, [Payments](https://github.com/goldnead/statamic-payments)
(`goldnead/statamic-payments` ^1.25) and [Products](https://github.com/goldnead/statamic-products)
(`goldnead/statamic-products` ^1.18).

## Installation

```sh
composer require goldnead/statamic-storefront
```

## Configuration

`storefront.cart_lifetime_days` defaults to 30. The cart cookie will use this duration.

## Development

For the unreleased scaffold, run `composer install` in this repository.
The test suite boots Statamic with Payments and Products and checks that
the provider loads the configuration and both translations. Run it with
`vendor/bin/phpunit`. The tests use an in-memory SQLite database and need
no payment credentials.
