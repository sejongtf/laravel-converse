---
name: converse-synology-chat
description: Configure and use the sejongtf/laravel-converse Synology Chat driver in a Laravel app. Activate for synology-chat connections, bot webhooks, slash commands, button actions, direct messages, or Synology Chat file delivery.
---

# Synology Chat for Laravel Converse

## Connect a bot

In the consuming Laravel app, add a named entry inside `connections` in
`config/converse.php`. The package auto-registers the `synology-chat` driver.

```php
'office-chat' => [
    'driver' => 'synology-chat',
    'url' => env('OFFICE_CHAT_URL'),
    'bot_token' => env('OFFICE_CHAT_BOT_TOKEN'),
    'slash_tokens' => env('OFFICE_CHAT_SLASH_TOKENS'),
    'lifecycle_messages' => [
        'received' => 'Received.',
        'processing_started' => 'Working on it…',
    ],
],
```

Add `office-chat` to the bot's existing connections in `routes/bot.php`. For an
app using the generated `Assistant` agent, the registration can be as simple as
the following.

```php
use App\Ai\Agents\Assistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', Assistant::class)->connection('office-chat');
```

- Use the DSM base URL for `url`, for example `https://nas.example.com:5001`.
  A pasted Chat incoming webhook URL is normalized to the DSM base URL,
  including any reverse proxy prefix. `SYNO.Chat.External` authenticates with
  the connection's Chat bot token. If the NAS uses a private CA, set `verify`
  to a trusted CA bundle path.
- For interactive setup, run `php artisan converse:setup office-chat --bot=assistant`.
  It checks access to the Chat user list, writes the URL and bot token to the
  app's `.env`, and prints the webhook URL. Set that URL manually under
  **Integration → Bots** in Synology Chat.
- When diagnosing a WebAPI failure, look for the operation in the English
  exception message. The driver replaces the bot token with `[redacted]`.
- Set the outgoing bot URL and the slash command URLs to
  `https://app.example.com/converse/assistant/office-chat`. The final segment is
  the connection name. Use the bot token for messages and button callbacks.
  Set `slash_tokens` to an array or comma-separated list of the tokens for
  the individual slash commands. Verify that the NAS can reach the Laravel
  webhook and that the app's queue worker is processing Converse jobs.

## Send messages, cards, and files

Each conversation targets a single Chat user ID. A thread reply retains its
thread ID. A slash command issued from a channel replies in the user's bot DM.
For proactive messages, use an ID or a username.

```php
Converse::directMessage('office-chat', '42', bot: 'assistant')
    ->send('Your report is ready.');
```

- Use Converse cards for interactive replies. Chat renders cards as text and
  buttons, with one button per select or radio option and inline links for
  link buttons. Use `withRaw('synology-chat', $payload)` when a card needs to
  supply a complete Chat-specific payload. For chunked messages, buttons and
  other payload fields are sent with the last chunk.
- Use a shared Laravel cache store for the app's web and queue processes.
  `cache_store` can override the app default for the connection. The
  driver uses this store to deduplicate lifecycle messages and recover a
  button post and its thread. After the cached post expires, the action still
  runs at the top level of the DM. Keep action handlers idempotent for repeated
  clicks.
- `lifecycle_messages` accepts optional strings. `received` posts after a
  successful message, slash command, or button webhook response.
  `processing_started` posts once when the agent starts. Omitting a stage or
  setting it to an empty string or `null` disables it.
- Chat downloads outgoing attachments from `file_url`. Use a URL that the NAS
  can reach or a storage disk that can generate a reachable temporary URL.
  For incoming files, Converse applies `converse.attachments.mime_types`,
  `converse.attachments.max_bytes`, and `converse.attachments.timeout`.

## Test the integration

Use `Http::fake()` for form POSTs to the NAS's `/webapi/entry.cgi` and assert
against the decoded `payload` field when testing outgoing bot messages. A
successful send response includes `data.succ.user_id_post_map` keyed by user ID.
For inbound tests, send form parameters to the Converse webhook. Button clicks
carry their action and bot token inside the JSON-encoded `payload` field.

For additional settings and behavior, find `docs/synology-chat.md` in the
installed `sejongtf/laravel-converse` package.
