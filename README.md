# Laravel Converse Extensions

Drivers and extensions for [Laravel Converse](https://github.com/laravel/converse).
The `synology-chat` driver connects Converse bots to Synology Chat 2.x for direct
messages, threaded replies, slash commands, interactive buttons, and file transfers.

## Requirements

- PHP 8.4 or later in the 8.x series with the cURL extension
- Laravel 13.38 or later in the 13.x series
- Laravel Converse 1.1 or later in the 1.x series
- A Synology Chat 2.x bot

## Installation

From your Laravel application's root, add the source repository and require the
`0.x` development branch. Composer needs access to the GitHub repository.

```bash
composer config repositories.sejongtf-laravel-converse vcs https://github.com/sejongtf/laravel-converse.git
composer require 'sejongtf/laravel-converse:0.x-dev'
```

Laravel auto-discovers the service provider and registers `synology-chat`. If you
are setting up Converse in the app for the first time, run
`php artisan converse:install --without-web` to scaffold the bot and publish the
configuration and migrations.

## Connect a Synology Chat bot

1. Add a named connection with `'driver' => 'synology-chat'` in
   `config/converse.php`, then add the connection to a bot in `routes/bot.php`.
2. Run `php artisan converse:setup <connection>` to verify the NAS address and
   bot token and obtain the webhook URL. Set it as the bot's outgoing URL in
   Synology Chat. The NAS must be able to reach that URL.
3. Apply pending Converse migrations with `php artisan migrate`, then make sure
   a queue worker is running, for example with `php artisan queue:work`. Send the
   bot a direct message in Chat to check the connection.

The [Synology Chat guide](docs/synology-chat.md) includes a complete configuration
example and details for slash commands, buttons, and attachments.

## Laravel Boost

The package ships the `converse-synology-chat` skill for coding agents working
on this integration. In an app with Laravel Boost, run `php artisan boost:install`
and select **Agent Skills**, `sejongtf/laravel-converse`, and your coding agent.
Run `php artisan boost:update` to refresh installed skills. See the
[bundled skill](resources/boost/skills/converse-synology-chat/SKILL.md) and the
[Laravel Boost package skill documentation](https://laravel.com/php/docs/13.x/boost#third-party-package-skills).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for local setup, checks, and pull requests.

## License

Released under the [MIT license](LICENSE).
