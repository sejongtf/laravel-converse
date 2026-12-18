# Contributing

## Local setup

Use PHP 8.4 or 8.5 with the cURL extension and Composer 2. Clone the repository,
then install the development dependencies from its root.

```bash
composer install
```

Pest runs the suite in this checkout. The feature tests boot a Laravel test
application through Orchestra Testbench and fake the Synology API. A NAS, a
deployed Laravel application, and bot credentials are unnecessary for the suite.

## Checks

Run the test suite and check formatting before opening a pull request.

```bash
composer test
composer lint:test
composer validate --strict
```

Use `composer test -- --filter='button answers'` to focus on a group of tests.
Use `composer lint` to apply Laravel Pint formatting. CI exercises the lowest and
highest resolvable dependencies on PHP 8.4 and 8.5. See the [CI workflow](.github/workflows/tests.yml).

## Reporting issues

In a [GitHub issue](https://github.com/sejongtf/laravel-converse/issues), include
reproduction steps, expected and actual behavior, and the PHP, Laravel, and
Converse versions. For a Synology issue, include the DSM and Chat versions and
the relevant request shape or WebAPI error code. Use fixtures or redact tokens,
private hostnames, and user data from payloads, command output, and screenshots.

## Submitting changes

- Base pull requests on `0.x`. Describe the user-visible change, the checks you
  ran, and any configuration or upgrade steps users need.
- Cover behavior changes with Pest. Use the shared helpers in
  [`tests/Pest.php`](tests/Pest.php) for fake HTTP responses and representative
  webhook payloads.
- Update the [Synology Chat guide](docs/synology-chat.md) and the
  [Laravel Boost skill](resources/boost/skills/converse-synology-chat/SKILL.md)
  when configuration or integration behavior they describe changes.
- Keep `composer.lock`, local configuration, and credentials out of the pull request.
