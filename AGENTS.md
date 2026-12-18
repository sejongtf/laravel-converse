# AGENTS.md

## Repository

This is the `sejongtf/laravel-converse` Composer library. Local development uses
Pest and Orchestra Testbench. Run Artisan integration commands in a consuming
Laravel app.

- [`src/ConverseServiceProvider.php`](src/ConverseServiceProvider.php) registers
  the `synology-chat` driver with the upstream `ConverseManager`.
- [`src/Drivers/SynologyChat/`](src/Drivers/SynologyChat/) implements the Converse
  driver contracts. `EventFactory` interprets webhook payloads, `CardRenderer`
  and `MarkdownRenderer` format replies, and `ExternalApi` wraps the
  `SYNO.Chat.External` operations through `WebApi/Client`.
- [`tests/Feature/Drivers/SynologyChat/`](tests/Feature/Drivers/SynologyChat/)
  covers the Laravel-facing driver and WebAPI behavior.
  [`tests/Unit/Drivers/SynologyChat/`](tests/Unit/Drivers/SynologyChat/) covers the
  standalone support utilities.

## Driver invariants

- The upstream manager caches driver instances. Keep request-specific state
  local to each call. Scope credentials and cache entries to the configured
  connection.
- `synology-chat` is both the registered driver key and the card raw platform
  key. A thread's channel ID is a Synology Chat user ID. Keep the thread ID
  when replying to a threaded post.
- Synology sends button callbacks as JSON inside the form's `payload` field.
  Preserve bot-token verification for button actions and command-specific
  tokens for slash commands. A successful inline button rewrite must dispatch
  `HandleInboundEvent` itself. A cache miss returns `null` so the upstream
  webhook controller dispatches the event.
- Keep WebAPI credentials in the form body and mask them in errors. Preserve
  Converse's rate limit and attachment error behavior when changing the client.

## Verification and docs

Run `composer test` for Pest and `composer lint:test` for Pint. Feature tests use
[`tests/Pest.php`](tests/Pest.php) fixtures and `Http::fake()` to exercise the
integration with synthetic credentials and payloads.

Update the [driver guide](docs/synology-chat.md) and the
[packaged Boost skill](resources/boost/skills/converse-synology-chat/SKILL.md)
alongside changes to the behavior those documents describe. Keep the Boost skill
usable from a consuming app after Boost copies it into an agent's skill directory.
