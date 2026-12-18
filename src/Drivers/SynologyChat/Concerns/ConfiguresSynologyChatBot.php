<?php

declare(strict_types=1);

namespace Sejongtf\LaravelConverse\Drivers\SynologyChat\Concerns;

use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\Support\Value;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\WebApi\Client;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * `php artisan converse:setup` 지원.
 *
 * Synology Chat 에는 봇의 발신 URL 을 등록하는 API 가 없다. 그래서 NAS 주소와 봇 토큰을 받아 확인하고
 * `.env` 에 쓴 뒤, Chat 화면에 넣을 URL 을 안내하는 데서 끝난다.
 */
trait ConfiguresSynologyChatBot
{
    /** NAS 주소와 토큰을 다시 묻는 최대 횟수 */
    protected const int SETUP_ATTEMPTS = 3;

    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'A Synology Chat bot (Synology Chat → Integration → Bots)',
            'The NAS address, reachable from the application',
            "The application's HTTPS URL, reachable from the NAS",
        ];
    }

    public function setup(Setup $setup): void
    {
        $url = $setup->webhookUrl();
        $current = $this->hasWorkingConnection();

        if ($current) {
            info('The NAS address and bot token are already configured.');
        }

        $chat = $current && confirm('Continue with the configured bot?', hint: 'Choose No to connect a different NAS or bot.')
            ? $this
            : $this->askForConnection($url);

        $setup->writeEnvironment([
            'url' => (string) Client::baseUrl(Value::string($chat->config['url'] ?? null)),
            'bot_token' => $chat->token('bot_token'),
        ]);

        $setup->finish('Your Synology Chat bot is ready', [
            "Set the bot's outgoing URL to [{$url}].",
            "Point slash commands to the same URL and enter their tokens as a comma-separated list in [{$setup->variable('slash_tokens')}].",
        ]);
    }

    protected function askForConnection(string $url): static
    {
        callout('Set up your Synology Chat bot', [
            'In Synology Chat, open Integration → Bots and create or select a bot.',
            "Set the outgoing URL to [{$url}] and copy the bot token.",
        ]);

        for ($attempt = 1; ; $attempt++) {
            $chat = $this->withConfig([
                // transform 으로 정규화하면 잘못된 주소가 빈 값이 되어 "Required." 만 보이므로 입력을 그대로 검사하고 나서 정규화한다.
                'url' => (string) Client::baseUrl(text(
                    label: 'Enter the NAS address',
                    placeholder: 'https://nas.example.com:5001',
                    default: (string) Value::string($this->config['url'] ?? null),
                    required: true,
                    validate: fn (string $value): ?string => Client::baseUrl($value) === null ? 'Enter an address that starts with http:// or https://.' : null,
                    hint: 'Use the DSM address where Chat is installed. An incoming webhook URL also works.',
                )),
                'bot_token' => password(
                    label: 'Enter the bot token',
                    required: true,
                    transform: fn (string $token): string => trim($token),
                ),
            ]);

            if ($chat->hasWorkingConnection()) {
                return $chat;
            }

            // 입력을 받을 수 없는 환경(비대화형 실행, 입력이 바닥난 테스트)에서 끝없이 다시 묻지 않도록 횟수를 둔다.
            if ($attempt >= self::SETUP_ATTEMPTS) {
                throw new DriverException('Could not connect to Synology Chat. Check the NAS address, bot token, and network access from the application to the NAS.');
            }

            error('Could not connect to Synology Chat. Check the NAS address and bot token.');
        }
    }

    /**
     * 봇 토큰으로 사용자 목록을 읽을 수 있으면 쓸 수 있는 연결이다.
     */
    protected function hasWorkingConnection(): bool
    {
        if ($this->token('bot_token') === '' || Client::baseUrl(Value::string($this->config['url'] ?? null)) === null) {
            return false;
        }

        try {
            $this->users();
        } catch (DriverException) {
            return false;
        }

        return true;
    }
}
