# Synology Chat

The driver connects Laravel Converse to a Synology Chat 2.x bot. Each connection calls
`SYNO.Chat.External` with its own NAS address and bot token.

## Connect a bot

Add a named connection under `connections` in `config/converse.php`.

```php
'office-chat' => [
    'driver' => 'synology-chat',
    'url' => env('OFFICE_CHAT_URL'),
    'bot_token' => env('OFFICE_CHAT_BOT_TOKEN'),
    'slash_tokens' => env('OFFICE_CHAT_SLASH_TOKENS'),
    'verify' => true,
    'timeout' => 30,
    'max_length' => 2000,
    'lifecycle_messages' => [
        'received' => '확인했습니다.',
        'processing_started' => '처리를 시작했습니다.',
    ],
    'cache_store' => null,
],
```

- `url` is the DSM base URL, such as `https://nas.example.com:5001`. You can also paste a Chat
  incoming webhook URL. The driver strips the CGI path and query and keeps a reverse proxy prefix.
- `bot_token` is the token from the Synology Chat bot. For slash commands, set `slash_tokens` to
  an array or a comma-separated list with the token for each command.
- `verify` defaults to TLS certificate verification and accepts a CA bundle path or `false`.
- `timeout` sets the WebAPI timeout in seconds. `max_length` sets the text length at which
  replies are split. Buttons and other payload fields go on the last part.
- `lifecycle_messages` is optional. `received` posts an acknowledgement after Laravel sends a
  successful HTTP response to a message, slash command, or button webhook. `processing_started`
  posts once per run when Converse starts the agent. If the agent starts immediately, the two
  posts can arrive in either order.
- Each stage accepts a non-empty string. Omitting a stage or setting it to an empty string or
  `null` disables it.
- `cache_store` defaults to the app's cache store. Configure the web and queue processes to
  share the store for lifecycle message deduplication and button post lookup.

Add the connection to a bot in `routes/bot.php`.

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('assistant')->connection('office-chat');
```

In Synology Chat, go to **Integration → Bots** and set the bot's outgoing URL to
`https://your-app.example.com/converse/assistant/office-chat`. Point the bot's slash commands
at the same URL. The general route is `/converse/{bot}/{connection}`.

Run `php artisan converse:setup office-chat` to check the NAS address and token by reading the
bot's user list. The command writes the connection's `OFFICE_CHAT_URL` and
`OFFICE_CHAT_BOT_TOKEN` variables to `.env` and prints the outgoing URL.

WebAPI exception messages identify the failed operation in English and include diagnostic
details when available. The driver replaces the bot token with `[redacted]` in those messages.

## Messages and files

- Each conversation targets a Chat user ID. Messages are direct messages and count as mentions.
  Replies go to the originating thread when there is one. Slash commands receive replies in the
  user's bot conversation.
- Cards become text and buttons. Select and radio options each get a button. Link buttons
  become links in the text. Use `$card->withRaw('synology-chat', [...])` to supply Chat payload
  fields directly.
- A button click can replace the original buttons with the choice and username. The driver
  caches button posts for 30 days. A click after the cache entry expires still reaches its
  action handler at the top level of the conversation. Use idempotent action handlers for
  repeated clicks.
- Outgoing attachments use `file_url`. The NAS must be able to reach that URL. Attachments
  stored on a Laravel disk and attachments created from bytes need a disk that supports
  temporary URLs.
- Incoming attachments initially use the MIME type inferred from the filename. Converse applies
  its `attachments.mime_types`, `attachments.timeout`, and `attachments.max_bytes` settings
  when staging the download.
- Synology Chat user IDs identify linked accounts. Use a user ID or username to open a direct
  message. Mentions render as `@u:<user_id>` when the ID is known.
