# Changelog

## 0.1.0 - 2026-12-18

Initial public release of `sejongtf/laravel-converse` on Packagist.

### Added

- Synology Chat 2.x driver for Laravel Converse with direct messages, threaded
  replies, slash commands, and mentions.
- Interactive buttons rendered from Converse cards, with callback handling.
- Outgoing attachments delivered by URL and incoming file downloads that honor
  Converse attachment limits.
- Interactive connection setup with `php artisan converse:setup` and optional
  messages that acknowledge incoming events or indicate processing has started.
- English WebAPI error messages with diagnostic details and bot token redaction.
- Synology Chat configuration guide and bundled Laravel Boost skill.
