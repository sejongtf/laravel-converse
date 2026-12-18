<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Thread;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\SynologyChatDriver;
use Sejongtf\LaravelConverse\Tests\TestCase;

uses(TestCase::class)->in('Feature');

const CHAT_URL = 'https://nas.test:5001';

const CHAT_ENDPOINT = 'https://nas.test:5001/webapi/entry.cgi';

const CHAT_BOT_TOKEN = 'bot-token';

const CHAT_SLASH_TOKEN = 'slash-token';

/**
 * @param  array<string, mixed>  $config
 */
function chatDriver(array $config = []): SynologyChatDriver
{
    return new SynologyChatDriver($config + [
        'name' => 'synology-chat',
        'driver' => SynologyChatDriver::DRIVER,
        'url' => CHAT_URL,
        'bot_token' => CHAT_BOT_TOKEN,
        'slash_tokens' => [CHAT_SLASH_TOKEN],
    ]);
}

/**
 * Form fields for a bot message webhook.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function chatMessagePayload(array $overrides = []): array
{
    return $overrides + [
        'token' => CHAT_BOT_TOKEN,
        'user_id' => '5',
        'username' => 'gdhong',
        'post_id' => '146028888230',
        'timestamp' => '1647060330657',
        'text' => 'Hello',
    ];
}

/**
 * Form fields for a button click webhook.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{payload: string}
 */
function chatButtonPayload(array $overrides = []): array
{
    return ['payload' => json_encode($overrides + [
        'actions' => [['type' => 'button', 'name' => 'approve', 'value' => 'doc-1', 'text' => 'Approve']],
        'callback_id' => 'converse',
        'post_id' => 777,
        'token' => CHAT_BOT_TOKEN,
        'user' => ['user_id' => 5, 'username' => 'gdhong'],
    ])];
}

/**
 * Successful WebAPI response body.
 *
 * @param  array<string, mixed>  $data
 * @return array{success: true, data: array<string, mixed>}
 */
function chatOk(array $data = []): array
{
    return ['success' => true, 'data' => $data];
}

/**
 * @param  array<string, mixed>  $data
 */
function fakeChatApi(array $data = []): void
{
    Http::fake(['nas.test:5001/*' => Http::response(chatOk($data))]);
}

function fakeChatUsers(): void
{
    fakeChatApi(['users' => [
        ['user_id' => 4, 'username' => 'admin', 'nickname' => '', 'type' => 'human', 'deleted' => false],
        ['user_id' => 5, 'username' => 'GDHong', 'nickname' => 'Gil-dong Hong', 'type' => 'human', 'deleted' => false],
        ['user_id' => 6, 'username' => 'gone', 'nickname' => '', 'type' => 'human', 'deleted' => true],
        ['user_id' => 7, 'username' => 'helper', 'nickname' => 'Assistant', 'type' => 'bot'],
    ]]);
}

/**
 * Decoded payloads sent in chatbot requests.
 *
 * @return list<array<string, mixed>>
 */
function sentChatPayloads(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => $pair[0]['api'] === 'SYNO.Chat.External' && $pair[0]['method'] === 'chatbot')
        ->map(fn (array $pair): array => json_decode($pair[0]['payload'], true))
        ->values()
        ->all();
}

function chatThread(string $userId = '5', ?string $threadId = null): Thread
{
    return new Thread('synology-chat', $userId, $threadId, directMessage: true);
}
