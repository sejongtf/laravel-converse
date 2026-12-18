# Laravel Converse Extensions

Drivers and extensions for [Laravel Converse](https://github.com/laravel/converse).

## Installation

```bash
composer require sejongtf/laravel-converse
```

Requires PHP 8.4 or later with cURL, Laravel 13.38 or later in the 13.x series, and Laravel
Converse 1.1 or later in the 1.x series. Laravel discovers the service provider automatically.

## Drivers

- [Synology Chat](docs/synology-chat.md) (`synology-chat`)

## Development

Run `composer install` to install dependencies, `composer test` to run the Pest suite, and
`composer lint:test` to check formatting.

MIT. See [LICENSE](LICENSE).
