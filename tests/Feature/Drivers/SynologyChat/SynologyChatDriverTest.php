<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Actions\StageInboundAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Markdown;
use Laravel\Converse\Setup;
use Laravel\Converse\User;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\SynologyChatDriver;

describe('registration', function () {
    it('builds the driver for a named connection', function () {
        config(['converse.connections.office-chat' => config('converse.connections.synology-chat')]);

        $driver = Converse::connection('office-chat');

        expect($driver)->toBeInstanceOf(SynologyChatDriver::class)
            ->and($driver->connection())->toBe('office-chat')
            ->and($driver->platform())->toBe('synology-chat');
    });

    it('supports thread statuses', function () {
        expect(chatThread()->supports(Capability::UpdateStatus))->toBeTrue();
    });
});

describe('verify', function () {
    it('accepts only configured bot and slash command tokens', function (mixed $token, bool $expected) {
        $request = Request::create('/converse/assistant/synology-chat', 'POST', ['token' => $token]);

        expect(chatDriver()->verify($request))->toBe($expected);
    })->with([
        'bot token' => [CHAT_BOT_TOKEN, true],
        'slash command token' => [CHAT_SLASH_TOKEN, true],
        'unknown token' => ['wrong-token', false],
        'case mismatch' => [strtoupper(CHAT_BOT_TOKEN), false],
        'empty token' => ['', false],
        'missing token' => [null, false],
        'array token' => [[CHAT_BOT_TOKEN], false],
    ]);

    it('reads the token inside the button payload JSON', function () {
        $valid = Request::create('/', 'POST', chatButtonPayload());
        $invalid = Request::create('/', 'POST', chatButtonPayload(['token' => 'wrong-token']));

        expect(chatDriver()->verify($valid))->toBeTrue()
            ->and(chatDriver()->verify($invalid))->toBeFalse();
    });

    it('rejects every request when no token is configured', function () {
        $driver = chatDriver(['bot_token' => '', 'slash_tokens' => []]);

        expect($driver->verify(Request::create('/', 'POST', ['token' => ''])))->toBeFalse()
            ->and($driver->verify(Request::create('/', 'POST', ['token' => CHAT_BOT_TOKEN])))->toBeFalse();
    });

    it('splits comma-separated slash command tokens', function () {
        $driver = chatDriver(['slash_tokens' => 'first-token, second-token']);

        expect($driver->verify(Request::create('/', 'POST', ['token' => 'second-token'])))->toBeTrue();
    });

    it('answers the webhook route with 404 for a wrong token and 204 for a valid one', function () {
        Queue::fake();
        Converse::bot('assistant')->connections(['synology-chat']);

        $this->post('/converse/assistant/synology-chat', chatMessagePayload(['token' => 'wrong-token']))->assertNotFound();
        $this->post('/converse/assistant/synology-chat', chatMessagePayload())->assertNoContent();

        Queue::assertPushed(HandleInboundEvent::class, 1);
    });
});

describe('button answers', function () {
    beforeEach(function () {
        Queue::fake();
        Converse::bot('assistant')->connections(['synology-chat']);
    });

    function sendApprovalCard(): void
    {
        fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 777]]]);

        Converse::connection('synology-chat')->sendMessage(chatThread(), Card::make('Approval request')->withChildren(
            Text::make('Please review the expense report.'),
            Actions::make(
                Button::make('approve')->withLabel('Approve')->withValue('doc-1')->primary(),
                Button::make('reject')->withLabel('Reject')->withValue('doc-1')->danger(),
            ),
        ));
    }

    it('rewrites the clicked post without buttons and still queues the action', function () {
        config(['converse.connections.synology-chat.lifecycle_messages.received' => 'Received.']);
        sendApprovalCard();

        $this->post('/converse/assistant/synology-chat', chatButtonPayload([
            'actions' => [['type' => 'button', 'name' => 'reject', 'value' => 'doc-1']],
        ]))
            ->assertOk()
            ->assertExactJson([
                'text' => "*Approval request*\n\nPlease review the expense report.",
                'attachments' => [['callback_id' => 'converse', 'text' => '✔ Reject · gdhong']],
            ]);

        Queue::assertPushed(HandleInboundEvent::class, 1);
        Queue::assertPushed(HandleInboundEvent::class, fn (HandleInboundEvent $job): bool => $job->bot() === 'assistant'
            && $job->chatConnection() === 'synology-chat'
            && Converse::connection('synology-chat')->events($job->payload())[0] instanceof Action);
        expect(sentChatPayloads())->toHaveCount(2)
            ->and(sentChatPayloads()[1])->toBe(['user_ids' => [5], 'text' => 'Received.']);
    });

    it('keeps attachment text and other attachments of a raw payload', function () {
        fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 777]]]);

        Converse::connection('synology-chat')->sendMessage(chatThread(), Card::make('raw')->withRaw('synology-chat', [
            'text' => 'Original post',
            'attachments' => [
                ['callback_id' => 'info', 'text' => 'For reference'],
                ['callback_id' => 'vote', 'text' => 'Choose an option', 'actions' => [
                    ['type' => 'button', 'name' => 'pick', 'value' => 'a', 'text' => 'A'],
                ]],
            ],
        ]));

        $this->post('/converse/assistant/synology-chat', chatButtonPayload([
            'actions' => [['type' => 'button', 'name' => 'pick', 'value' => 'a']],
            'callback_id' => 'vote',
            'user' => ['user_id' => 5],
        ]))->assertExactJson([
            'text' => 'Original post',
            'attachments' => [
                ['callback_id' => 'info', 'text' => 'For reference'],
                ['callback_id' => 'vote', 'text' => "Choose an option\n✔ A"],
            ],
        ]);
    });

    it('leaves the post alone when the sent post is not cached', function () {
        config(['converse.connections.synology-chat.lifecycle_messages.received' => 'Received.']);
        fakeChatApi();

        $this->post('/converse/assistant/synology-chat', chatButtonPayload())->assertNoContent();

        Queue::assertPushed(HandleInboundEvent::class, 1);
        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'text' => 'Received.']]);
    });

    it('does not cache posts without buttons', function () {
        fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 777]]]);
        Converse::connection('synology-chat')->sendMessage(chatThread(), 'A plain message');

        $this->post('/converse/assistant/synology-chat', chatButtonPayload())->assertNoContent();
    });

    it('uses the configured cache store', function () {
        config(['converse.connections.synology-chat.cache_store' => 'array', 'cache.default' => 'file']);
        sendApprovalCard();

        expect(cache()->store('array')->get('converse:synology-chat:synology-chat:post:777'))->toBeArray()
            ->and(cache()->store('file')->has('converse:synology-chat:synology-chat:post:777'))->toBeFalse();
    });

    it('still sends when caching fails', function () {
        config(['converse.connections.synology-chat.cache_store' => 'missing-store']);
        sendApprovalCard();

        expect(sentChatPayloads())->toHaveCount(1);
    });
});

describe('events', function () {
    it('turns a chatbot message into a direct message mention', function () {
        $events = [...chatDriver()->events(chatMessagePayload())];

        expect($events)->toHaveCount(1);

        /** @var Message $message */
        $message = $events[0];

        expect($message)->toBeInstanceOf(Message::class)
            ->and($message->text())->toBe('Hello')
            ->and($message->id())->toBe('146028888230')
            ->and($message->isDirectMessage())->toBeTrue()
            ->and($message->isMention())->toBeTrue()
            ->and($message->user()->id())->toBe('5')
            ->and($message->user()->username())->toBe('gdhong')
            ->and($message->thread()->connection())->toBe('synology-chat')
            ->and($message->thread()->channel()->id())->toBe('5')
            ->and($message->thread()->isDirectMessage())->toBeTrue()
            ->and($message->sentAt()->getTimestamp())->toBe(1647060330);
    });

    it('accepts a timestamp in seconds', function () {
        $message = [...chatDriver()->events(chatMessagePayload(['timestamp' => '1647060330']))][0];

        expect($message->sentAt()->getTimestamp())->toBe(1647060330);
    });

    it('attaches the file named in a chatbot message', function (string $name, string $mimeType, AttachmentType $type) {
        $message = [...chatDriver()->events(chatMessagePayload(['text' => '', 'file_name' => $name]))][0];

        expect($message->attachments())->toHaveCount(1);

        /** @var Attachment $attachment */
        $attachment = $message->attachments()->first();

        expect($attachment->name())->toBe($name)
            ->and($attachment->id())->toBe('146028888230')
            ->and($attachment->mimeType())->toBe($mimeType)
            ->and($attachment->type())->toBe($type)
            ->and($attachment->url())->toBeNull();
    })->with([
        'pdf' => ['résumé.pdf', 'application/pdf', AttachmentType::Document],
        'upper-case image extension' => ['photo.JPG', 'image/jpeg', AttachmentType::Image],
        'unknown extension' => ['data.zzz', Attachment::DEFAULT_MIME_TYPE, AttachmentType::Document],
        'no extension' => ['README', Attachment::DEFAULT_MIME_TYPE, AttachmentType::Document],
    ]);

    it('has no attachments without a file name', function (array $overrides) {
        $message = [...chatDriver()->events(chatMessagePayload($overrides))][0];

        expect($message->hasAttachments())->toBeFalse();
    })->with([
        'missing' => [[]],
        'blank' => [['file_name' => ' ']],
    ]);

    it('turns a button click into an action', function () {
        $events = [...chatDriver()->events(chatButtonPayload())];

        expect($events)->toHaveCount(1);

        /** @var Action $action */
        $action = $events[0];

        expect($action)->toBeInstanceOf(Action::class)
            ->and($action->actionId())->toBe('approve')
            ->and($action->value())->toBe('doc-1')
            ->and($action->messageId())->toBe('777')
            ->and($action->user()->id())->toBe('5')
            ->and($action->thread()->channel()->id())->toBe('5')
            ->and($action->raw())->not->toHaveKey('token');
    });

    it('turns a slash command into a command answered in the bot conversation', function (array $fields, string $name, string $text) {
        $events = [...chatDriver()->events([
            'token' => CHAT_SLASH_TOKEN,
            'channel_id' => '3',
            'channel_name' => 'general',
            'user_id' => '5',
            'username' => 'gdhong',
            'post_id' => '900',
            'timestamp' => '1647060330657',
            ...$fields,
        ])];

        expect($events)->toHaveCount(1);

        /** @var Command $command */
        $command = $events[0];

        expect($command)->toBeInstanceOf(Command::class)
            ->and($command->name())->toBe($name)
            ->and($command->text())->toBe($text)
            ->and($command->thread()->channel()->id())->toBe('5')
            ->and($command->raw())->toMatchArray(['channel_id' => '3', 'channel_name' => 'general'])
            ->and($command->raw())->not->toHaveKey('token');
    })->with([
        'trigger word and full text' => [['trigger_word' => '/lunch', 'text' => '/lunch today'], 'lunch', 'today'],
        'trigger word without slash' => [['trigger_word' => 'lunch', 'text' => 'lunch today'], 'lunch', 'today'],
        'text without trigger word' => [['text' => '/lunch tomorrow at noon'], 'lunch', 'tomorrow at noon'],
        'arguments only' => [['trigger_word' => '/lunch', 'text' => 'today'], 'lunch', 'today'],
    ]);

    it('ignores incomplete or unauthenticated payloads', function (array $payload) {
        expect([...chatDriver()->events($payload)])->toBe([]);
    })->with([
        'missing user id' => [chatMessagePayload(['user_id' => ''])],
        'non-numeric user id' => [chatMessagePayload(['user_id' => 'abc'])],
        'missing post id' => [chatMessagePayload(['post_id' => ''])],
        'unknown token' => [chatMessagePayload(['token' => 'wrong-token'])],
        'button with slash token' => [chatButtonPayload(['token' => CHAT_SLASH_TOKEN])],
        'button without actions' => [chatButtonPayload(['actions' => []])],
        'button without user' => [chatButtonPayload(['user' => []])],
        'broken button JSON' => [['payload' => '{', 'token' => 'wrong-token']],
        'slash command without text' => [['token' => CHAT_SLASH_TOKEN, 'user_id' => '5', 'text' => '']],
    ]);
});

describe('sendMessage', function () {
    it('sends text to the conversation user through the chatbot API', function () {
        fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 1234]]]);

        $sent = chatDriver()->sendMessage(chatThread(), "First line\nSecond line");

        expect($sent->id())->toBe('1234')
            ->and(sentChatPayloads())->toBe([['user_ids' => [5], 'text' => "First line\nSecond line"]]);

        Http::assertSent(fn (HttpRequest $request): bool => $request['token'] === CHAT_BOT_TOKEN && $request['version'] == 2);
    });

    it('posts a form to the WebAPI entry point without putting the token in the URL', function () {
        fakeChatApi();

        chatDriver(['url' => 'https://nas.test:5001/webapi/entry.cgi?api=SYNO.Chat.External'])->sendMessage(chatThread(), 'Hello');

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === CHAT_ENDPOINT
            && $request->isForm()
            && $request['api'] === 'SYNO.Chat.External'
            && $request['method'] === 'chatbot');
    });

    it('falls back to a generated id when the response has no post id', function () {
        fakeChatApi();

        expect(chatDriver()->sendMessage(chatThread(), 'Hello')->id())->not->toBe('');
    });

    it('throws when chat reports a failed recipient', function () {
        fakeChatApi(['succ' => ['user_id_post_map' => []], 'fail' => ['5' => 'chatbot cannot initiate']]);

        expect(fn () => chatDriver()->sendMessage(chatThread(), 'Hello'))
            ->toThrow(DriverException::class, 'chatbot cannot initiate');
    });

    it('converts markdown before sending', function () {
        fakeChatApi();

        chatDriver()->sendMessage(chatThread(), Markdown::make(
            "# Approval status\nThere are **3 items**. Open the [inbox](https://approvals.test/documents). `**code**`"
        ));

        expect(sentChatPayloads()[0]['text'])
            ->toBe("*Approval status*\nThere are *3 items*\u{FEFF}. Open the <https://approvals.test/documents|inbox>. `**code**`");
    });

    it('renders card buttons as attachments and link buttons as links', function () {
        fakeChatApi();

        $card = Card::make('Approval request')
            ->withChildren(
                Text::make('Please review the **expense report**.'),
                Fields::make(Field::make('Amount', '10,000 KRW')),
                Actions::make(
                    Button::make('approve')->withLabel('Approve')->withValue('doc-1')->primary(),
                    Button::make('reject')->withLabel('Reject')->withValue('doc-1')->danger(),
                    LinkButton::make('Open document', 'https://approvals.test/documents/1'),
                ),
            );

        chatDriver()->sendMessage(chatThread(), $card);

        $payload = sentChatPayloads()[0];

        expect($payload['text'])->toBe("*Approval request*\n\nPlease review the *expense report*\u{FEFF}.\n\n*Amount:* 10,000 KRW\n\n<https://approvals.test/documents/1|Open document>")
            ->and($payload['attachments'])->toBe([[
                'callback_id' => 'converse',
                'text' => '',
                'actions' => [
                    ['type' => 'button', 'name' => 'approve', 'value' => 'doc-1', 'text' => 'Approve', 'style' => 'green'],
                    ['type' => 'button', 'name' => 'reject', 'value' => 'doc-1', 'text' => 'Reject', 'style' => 'red'],
                ],
            ]]);
    });

    it('renders select options as one button each', function () {
        fakeChatApi();

        $card = Card::make('Select a period')->withChildren(Actions::make(
            Select::make('period')->option('This month', 'month')->option('This year', 'year'),
        ));

        chatDriver()->sendMessage(chatThread(), $card);

        expect(sentChatPayloads()[0]['attachments'][0]['actions'])->toBe([
            ['type' => 'button', 'name' => 'period', 'value' => 'month', 'text' => 'This month', 'style' => 'grey'],
            ['type' => 'button', 'name' => 'period', 'value' => 'year', 'text' => 'This year', 'style' => 'grey'],
        ]);
    });

    it('passes a raw synology-chat payload through unchanged', function () {
        fakeChatApi();

        chatDriver()->sendMessage(chatThread(), Card::make('Ignored title')->withRaw(SynologyChatDriver::DRIVER, ['text' => 'Original text']));

        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'text' => 'Original text']]);
    });

    it('splits long text on line breaks and attaches buttons to the last part only', function () {
        fakeChatApi();

        $line = str_repeat('é', 999);
        $card = Card::make()->withChildren(
            Text::make("{$line}\n{$line}\n{$line}")->asRaw(),
            Actions::make(Button::make('ok')->withLabel('Confirm')),
        );

        chatDriver()->sendMessage(chatThread(), $card);

        $payloads = sentChatPayloads();

        expect($payloads)->toHaveCount(2)
            ->and($payloads[0]['text'])->toBe("{$line}\n{$line}")
            ->and($payloads[0])->not->toHaveKey('attachments')
            ->and($payloads[1]['text'])->toBe($line)
            ->and($payloads[1]['attachments'][0]['actions'][0]['name'])->toBe('ok');
    });

    it('honours a configured maximum length', function () {
        fakeChatApi();

        chatDriver(['max_length' => 3])->sendMessage(chatThread(), "go\ncafés");

        expect(array_column(sentChatPayloads(), 'text'))->toBe(['go', 'caf', 'és']);
    });

    it('throws a driver exception when the API fails, without leaking the token', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => false, 'error' => ['code' => 120]])]);

        try {
            chatDriver()->sendMessage(chatThread(), 'Hello');
            $this->fail('Expected a DriverException.');
        } catch (DriverException $exception) {
            expect($exception->getMessage())->not->toContain(CHAT_BOT_TOKEN);
        }
    });

    it('refuses to send without a bot token', function () {
        Http::fake();

        expect(fn () => chatDriver(['bot_token' => ''])->sendMessage(chatThread(), 'Hello'))
            ->toThrow(DriverException::class, 'bot_token');

        Http::assertNothingSent();
    });

    it('refuses to send to a thread that is not a user id', function () {
        Http::fake();

        expect(fn () => chatDriver()->sendMessage(chatThread('general'), 'Hello'))
            ->toThrow(DriverException::class);

        Http::assertNothingSent();
    });
});

describe('sendAttachment', function () {
    it('sends a remote attachment url as file_url', function () {
        fakeChatApi();

        chatDriver()->sendAttachment(
            chatThread(),
            Attachment::fromUrl('https://files.test/report.pdf', 'report.pdf', 'application/pdf'),
            'Report',
        );

        expect(sentChatPayloads())->toBe([[
            'user_ids' => [5],
            'text' => 'Report',
            'file_url' => 'https://files.test/report.pdf',
        ]]);
    });

    it('sends a stored attachment through a temporary url', function () {
        fakeChatApi();
        Storage::fake('reports');
        Storage::disk('reports')->put('monthly.pdf', 'pdf');
        Storage::disk('reports')->buildTemporaryUrlsUsing(
            fn (string $path): string => "https://approvals.test/temp/{$path}",
        );

        chatDriver()->sendAttachment(chatThread(), Attachment::fromStorage('monthly.pdf', 'reports'));

        expect(sentChatPayloads()[0]['file_url'])->toBe('https://approvals.test/temp/monthly.pdf');
    });
});

describe('downloadAttachment', function () {
    it('downloads the file of a post with the bot token and the attachment timeout', function () {
        Http::fake(['nas.test:5001/*' => function (HttpRequest $request, array $options) {
            expect($options['timeout'])->toBe(4);

            return Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']);
        }]);

        $attachment = new Attachment(AttachmentType::Document, 'application/pdf', 'résumé.pdf', id: '146028888230');

        expect(chatDriver()->downloadAttachment($attachment, 1024, 4))->toBe('%PDF-1.4');

        Http::assertSent(fn (HttpRequest $request): bool => $request['api'] === 'SYNO.Chat.External'
            && $request['method'] === 'post_file_get'
            && (int) $request['version'] === 2
            && $request['token'] === CHAT_BOT_TOKEN
            && (string) $request['post_id'] === '146028888230');
    });

    it('rejects a file larger than the limit', function () {
        Http::fake(['nas.test:5001/*' => Http::response('12345', 200, ['Content-Type' => 'application/octet-stream'])]);

        $attachment = new Attachment(AttachmentType::Document, name: 'big.bin', id: '1');

        expect(fn () => chatDriver()->downloadAttachment($attachment, 4, 30))
            ->toThrow(AttachmentTooLargeException::class);
    });

    it('throws an attachment exception when the API fails, without leaking the token', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => false, 'error' => ['code' => 117]])]);

        try {
            chatDriver()->downloadAttachment(new Attachment(AttachmentType::Document, id: '1'), 1024, 30);
            $this->fail('Expected an AttachmentException.');
        } catch (AttachmentException $exception) {
            expect($exception->getMessage())->toContain('Failed to download the attachment for Synology Chat post [1].')
                ->and($exception->getMessage())->toContain('117')
                ->and($exception->getCode())->toBe(117)
                ->and($exception->getMessage())->not->toContain(CHAT_BOT_TOKEN);
        }
    });

    it('returns a real JSON file unchanged', function () {
        Http::fake(['nas.test:5001/*' => Http::response('{"success":true,"rows":[1]}', 200, ['Content-Type' => 'application/json'])]);

        expect(chatDriver()->downloadAttachment(new Attachment(AttachmentType::Document, name: 'data.json', id: '1'), 1024, 30))
            ->toBe('{"success":true,"rows":[1]}');
    });

    it('rejects a file whose declared length exceeds the limit before reading it', function () {
        Http::fake(['nas.test:5001/*' => Http::response('1234', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '5000'])]);

        expect(fn () => chatDriver()->downloadAttachment(new Attachment(AttachmentType::Document, id: '1'), 1024, 30))
            ->toThrow(AttachmentTooLargeException::class);
    });

    it('refuses an attachment without a post id', function (?string $id) {
        Http::fake();

        expect(fn () => chatDriver()->downloadAttachment(new Attachment(AttachmentType::Document, id: $id), 1024, 30))
            ->toThrow(AttachmentException::class);

        Http::assertNothingSent();
    })->with([
        'missing' => [null],
        'not numeric' => ['../1'],
    ]);

    it('lets Converse stage a file sent to the bot', function () {
        Storage::fake('attachments');
        config(['converse.attachments.disk' => 'attachments']);
        Http::fake(['nas.test:5001/*' => Http::response("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n", 200, ['Content-Type' => 'application/pdf'])]);

        $driver = chatDriver();
        $message = [...$driver->events(chatMessagePayload(['text' => '', 'file_name' => 'résumé.pdf']))][0];

        $staged = app(StageInboundAttachmentsAction::class)->handle($driver, $message);

        expect($staged->unavailableAttachments())->toBeEmpty()
            ->and($staged->attachments())->toHaveCount(1)
            ->and($staged->attachments()->first()->name())->toBe('résumé.pdf')
            ->and($staged->attachments()->first()->mimeType())->toBe('application/pdf')
            ->and($staged->attachments()->first()->contents())->toStartWith('%PDF-1.4');
    });
});

describe('users', function () {
    it('finds a user by id from the bot user list', function () {
        fakeChatUsers();

        $user = chatDriver()->getUser('5');

        expect($user)->toBeInstanceOf(User::class)
            ->and($user->id())->toBe('5')
            ->and($user->name())->toBe('Gil-dong Hong')
            ->and($user->username())->toBe('GDHong')
            ->and($user->isBot())->toBeFalse()
            ->and(chatDriver()->getUser('7')?->isBot())->toBeTrue()
            ->and(chatDriver()->getUser('4')?->name())->toBe('admin');

        Http::assertSent(fn (HttpRequest $request): bool => $request['method'] === 'user_list' && $request['token'] === CHAT_BOT_TOKEN);
    });

    it('finds a user by username regardless of case and a leading @', function () {
        fakeChatUsers();

        expect(chatDriver()->findUser('gdhong')?->id())->toBe('5')
            ->and(chatDriver()->findUser('@GDHONG')?->id())->toBe('5');
    });

    it('skips deleted and unknown users', function () {
        fakeChatUsers();

        expect(chatDriver()->getUser('6'))->toBeNull()
            ->and(chatDriver()->findUser('gone'))->toBeNull()
            ->and(chatDriver()->getUser('99'))->toBeNull()
            ->and(chatDriver()->getUser('abc'))->toBeNull()
            ->and(chatDriver()->findUser(''))->toBeNull();
    });

    it('opens a direct message by user id without calling DSM', function () {
        Http::fake();

        $thread = chatDriver()->openDirectMessage('5');

        expect($thread->channel()->id())->toBe('5')
            ->and($thread->connection())->toBe('synology-chat')
            ->and($thread->isDirectMessage())->toBeTrue();

        Http::assertNothingSent();
    });

    it('opens a direct message by username', function () {
        fakeChatUsers();

        expect(chatDriver()->openDirectMessage('gdhong')->channel()->id())->toBe('5');
    });

    it('throws when the direct message recipient is unknown', function () {
        fakeChatUsers();

        expect(fn () => chatDriver()->openDirectMessage('nobody'))->toThrow(DriverException::class);
    });

    it('keys linked accounts by numeric user id only', function () {
        expect(chatDriver()->accountKey(new User('5', username: 'gdhong')))->toBe('5')
            ->and(chatDriver()->accountKey(new User('gdhong')))->toBeNull()
            ->and(chatDriver()->accountKey(new User('0')))->toBeNull();
    });

    it('mentions a user by id, or by username when the id is unknown', function () {
        expect((string) chatDriver()->mention(new User('5', username: 'gdhong')))->toBe('@u:5')
            ->and((string) chatDriver()->mention('5'))->toBe('@u:5')
            ->and((string) chatDriver()->mention(new User('gdhong', username: 'gdhong')))->toBe('@gdhong')
            ->and((string) chatDriver()->mention('admin'))->toBe('@admin');
    });
});

describe('setup', function () {
    beforeEach(function () {
        // 앞서 돈 Artisan 명령이 전역 Prompt 상태를 콘솔 대체 입력으로 바꿔 둔다. fallbackWhen() 은
        // 켜기만 하고, 최신 Testbench 만 테스트마다 되돌린다(최저 버전 매트릭스에서는 남는다).
        Closure::bind(static fn () => Prompt::$shouldFallback = false, null, Prompt::class)();

        config(['app.url' => 'https://app.example.com']);

        $this->envFile = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($this->envFile, "APP_NAME=test\n");

        $this->setup = new Setup(
            Converse::bot('assistant')->connections(['synology-chat']),
            'synology-chat',
            $this->envFile,
            'Synology Chat',
        );
    });

    afterEach(function () {
        @unlink($this->envFile);
    });

    // 키 순서: Converse 가 묻는 앱 주소, NAS 주소, 봇 토큰. 키가 모자라면 Prompt::fake 는 마지막 키를 끝없이
    // 되풀이하므로 검증에 걸린 프롬프트가 멈추지 않는다(phpunit.xml.dist 의 memory_limit 이 끊는다).
    it('asks for a bot token, checks it and writes it to the environment', function () {
        fakeChatUsers();
        Prompt::fake([Key::ENTER, Key::ENTER, 'n', 'e', 'w', Key::ENTER]);

        chatDriver(['bot_token' => ''])->setup($this->setup);

        expect(file_get_contents($this->envFile))->toContain('SYNOLOGY_CHAT_BOT_TOKEN=new');

        Http::assertSent(fn (HttpRequest $request): bool => $request['method'] === 'user_list' && $request['token'] === 'new');
        Prompt::assertStrippedOutputContains('Enter the bot token');
        Prompt::assertStrippedOutputContains('Your Synology Chat bot is ready');
        Prompt::assertStrippedOutputContains('https://app.example.com/converse/assistant/synology-chat');
        Prompt::assertStrippedOutputContains('SYNOLOGY_CHAT_SLASH_TOKENS');
    });

    it('asks for the NAS address and writes the normalized address', function () {
        fakeChatUsers();
        Prompt::fake([
            Key::ENTER,
            ...str_split('ftp://nas'), Key::ENTER,
            ...array_fill(0, 9, Key::BACKSPACE), ...str_split('https://nas.test:5001/webapi/entry.cgi'), Key::ENTER,
            ...str_split('new-token'), Key::ENTER,
        ]);

        config(['converse.connections.synology-chat.url' => null]);
        chatDriver(['url' => null, 'bot_token' => ''])->setup($this->setup);

        expect(file_get_contents($this->envFile))->toContain('SYNOLOGY_CHAT_URL="'.CHAT_URL.'"')
            ->and(file_get_contents($this->envFile))->toContain('SYNOLOGY_CHAT_BOT_TOKEN="new-token"');

        Prompt::assertStrippedOutputContains('Enter the NAS address');
        Prompt::assertStrippedOutputContains('Enter an address that starts with http:// or https://.');
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === CHAT_ENDPOINT && $request['method'] === 'user_list');
    });

    it('gives up after three rejected attempts instead of asking forever', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => false, 'error' => ['code' => 105]])]);
        Prompt::fake([Key::ENTER, ...array_merge(...array_fill(0, 3, [Key::ENTER, 'x', Key::ENTER]))]);

        expect(fn () => chatDriver(['bot_token' => ''])->setup($this->setup))
            ->toThrow(DriverException::class, 'Could not connect to Synology Chat.');

        Prompt::assertStrippedOutputContains('Check the NAS address and bot token.');
        Http::assertSentCount(3);
    });

    it('keeps a working bot token when confirmed', function () {
        fakeChatUsers();
        Prompt::fake([Key::ENTER, Key::ENTER]);

        chatDriver()->setup($this->setup);

        // 설정과 같은 값은 Setup 이 다시 쓰지 않는다.
        expect(file_get_contents($this->envFile))->toBe("APP_NAME=test\n");

        Http::assertSent(fn (HttpRequest $request): bool => $request['method'] === 'user_list' && $request['token'] === CHAT_BOT_TOKEN);
        Prompt::assertStrippedOutputContains('The NAS address and bot token are already configured.');
        Prompt::assertStrippedOutputContains('Continue with the configured bot?');
    });

    it('lists what setup needs', function () {
        expect(chatDriver()->setupRequirements())->toBe([
            'A Synology Chat bot (Synology Chat → Integration → Bots)',
            'The NAS address, reachable from the application',
            "The application's HTTPS URL, reachable from the NAS",
        ]);
    });
});

describe('threads', function () {
    it('puts a message written in a thread into that thread', function () {
        $message = [...chatDriver()->events(chatMessagePayload(['thread_id' => '146028880000']))][0];

        expect($message->thread()->channel()->id())->toBe('5')
            ->and($message->thread()->id())->toBe('146028880000')
            ->and($message->thread()->isDirectMessage())->toBeTrue();
    });

    it('treats a missing, zero or self thread id as the top level', function (mixed $threadId) {
        $message = [...chatDriver()->events(chatMessagePayload(['thread_id' => $threadId]))][0];

        expect($message->thread()->id())->toBeNull();
    })->with([
        'missing' => [null],
        'zero' => ['0'],
        'the post itself' => ['146028888230'],
    ]);

    it('replies in the thread of the conversation', function () {
        fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 1234]]]);

        chatDriver()->sendMessage(chatThread('5', '146028880000'), 'Reply');

        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'thread_id' => 146028880000, 'text' => 'Reply']]);
    });

    it('sends every part of a long reply to the same thread', function () {
        fakeChatApi();

        chatDriver(['max_length' => 3])->sendMessage(chatThread('5', '42'), "go\non");

        expect(array_column(sentChatPayloads(), 'thread_id'))->toBe([42, 42]);
    });

    it('routes a button click back to the thread its post was sent to', function () {
        fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 777]]]);

        chatDriver()->sendMessage(chatThread('5', '42'), Card::make('Confirm')->withChildren(Actions::make(Button::make('approve')->withLabel('Approve'))));

        $action = [...chatDriver()->events(chatButtonPayload())][0];

        expect($action)->toBeInstanceOf(Action::class)
            ->and($action->thread()->channel()->id())->toBe('5')
            ->and($action->thread()->id())->toBe('42');
    });

    it('routes a button click to the top level when its post is unknown', function () {
        expect([...chatDriver()->events(chatButtonPayload())][0]->thread()->id())->toBeNull();
    });
});

describe('receipt messages', function () {
    beforeEach(function () {
        config(['converse.connections.synology-chat.lifecycle_messages' => [
            'received' => 'Received.',
            'processing_started' => 'Working on it…',
        ]]);
        Queue::fake();
        Converse::bot('assistant')->connections(['synology-chat']);
    });

    it('sends the receipt to the original thread after the webhook response', function () {
        fakeChatApi();

        $kernel = app(Kernel::class);
        $request = Request::create('/converse/assistant/synology-chat', 'POST', chatMessagePayload(['thread_id' => '42']));
        $response = $kernel->handle($request);

        expect($response->getStatusCode())->toBe(204);
        Queue::assertPushed(HandleInboundEvent::class, 1);
        Http::assertNothingSent();

        $kernel->terminate($request, $response);
        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'thread_id' => 42, 'text' => 'Received.']]);

        chatThread('5', '42')->updateStatus();
        expect(array_column(sentChatPayloads(), 'text'))->toBe(['Received.', 'Working on it…']);
    });

    it('only sends one receipt per event id for repeated webhooks', function () {
        fakeChatApi();

        $this->post('/converse/assistant/synology-chat', chatMessagePayload())->assertNoContent();
        $this->post('/converse/assistant/synology-chat', chatMessagePayload())->assertNoContent();
        $this->post('/converse/assistant/synology-chat', chatMessagePayload(['post_id' => '1234']))->assertNoContent();

        expect(array_column(sentChatPayloads(), 'text'))->toBe(['Received.', 'Received.']);
    });

    it('sends receipts only for authenticated and recognized events', function () {
        Http::fake();

        $this->post('/converse/assistant/synology-chat', chatMessagePayload(['token' => 'wrong-token']))->assertNotFound();
        $this->post('/converse/assistant/synology-chat', chatMessagePayload(['user_id' => '']))->assertNoContent();
        $this->post('/converse/assistant/synology-chat', chatButtonPayload(['token' => CHAT_SLASH_TOKEN]))->assertNoContent();

        Http::assertNothingSent();
    });

    it('sends slash command receipts to the bot conversation', function () {
        fakeChatApi();

        $this->post('/converse/assistant/synology-chat', chatMessagePayload([
            'token' => CHAT_SLASH_TOKEN,
            'channel_id' => '42',
            'trigger_word' => '/help',
            'text' => '/help',
        ]))->assertNoContent();

        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'text' => 'Received.']]);
    });

    it('reports receipt failures and can send the receipt on a repeated webhook', function () {
        Exceptions::fake();
        Http::fake(['nas.test:5001/*' => Http::sequence()->pushStatus(429)->push(chatOk())]);

        $this->post('/converse/assistant/synology-chat', chatMessagePayload())->assertNoContent();
        $this->post('/converse/assistant/synology-chat', chatMessagePayload())->assertNoContent();

        Queue::assertPushed(HandleInboundEvent::class, 2);
        Exceptions::assertReported(RateLimitedException::class);
        expect(array_column(sentChatPayloads(), 'text'))->toBe(['Received.', 'Received.']);
    });
});

describe('status', function () {
    beforeEach(fn () => fakeChatApi(['succ' => ['user_id_post_map' => ['5' => 1234]]]));

    it('posts the status message when Converse starts working', function (?ThreadStatus $status) {
        chatDriver(['lifecycle_messages' => ['processing_started' => ' Working on it… ']])->updateStatus(chatThread(), $status);

        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'text' => 'Working on it…']]);
    })->with([
        'no status' => [null],
        'thinking' => [ThreadStatus::Thinking],
    ]);

    it('posts the status message to the thread', function () {
        chatDriver(['lifecycle_messages' => ['processing_started' => 'Working on it…']])->updateStatus(chatThread('5', '42'));

        expect(sentChatPayloads())->toBe([['user_ids' => [5], 'thread_id' => 42, 'text' => 'Working on it…']]);
    });

    it('ignores step statuses and idle', function (ThreadStatus|string $status) {
        chatDriver(['lifecycle_messages' => ['processing_started' => 'Working on it…']])->updateStatus(chatThread(), $status);

        Http::assertNothingSent();
    })->with([
        'step' => ['Running search...'],
        'idle' => [ThreadStatus::Idle],
    ]);

    it('posts once per run and thread', function () {
        $driver = chatDriver(['lifecycle_messages' => ['processing_started' => 'Working on it…']]);

        $driver->updateStatus(chatThread());
        $driver->updateStatus(chatThread());
        $driver->updateStatus(chatThread('5', '42'));
        $driver->updateStatus(chatThread(), ThreadStatus::Idle);
        $driver->updateStatus(chatThread());

        expect(sentChatPayloads())->toBe([
            ['user_ids' => [5], 'text' => 'Working on it…'],
            ['user_ids' => [5], 'thread_id' => 42, 'text' => 'Working on it…'],
            ['user_ids' => [5], 'text' => 'Working on it…'],
        ]);
    });

    it('stays silent without a processing started message', function (array $messages) {
        chatDriver(['lifecycle_messages' => $messages])->updateStatus(chatThread());

        Http::assertNothingSent();
    })->with([
        'missing' => [['received' => 'Received.']],
        'null' => [['processing_started' => null]],
        'false' => [['processing_started' => false]],
        'empty' => [['processing_started' => '']],
        'blank' => [['processing_started' => '  ']],
        'array' => [['processing_started' => ['resolver' => 'SomeClass']]],
    ]);

    it('is used by Converse when a run starts and ends', function () {
        config(['converse.connections.synology-chat.lifecycle_messages.processing_started' => 'Working on it…']);

        chatThread()->updateStatus();
        chatThread()->updateStatus('Running search...');
        chatThread()->clearStatus();
        chatThread()->updateStatus();

        expect(sentChatPayloads())->toHaveCount(2);
    });
});

describe('connection', function () {
    it('refuses to call the API without a valid NAS address', function (mixed $url) {
        Http::fake();

        expect(fn () => chatDriver(['url' => $url])->sendMessage(chatThread(), 'Hello'))
            ->toThrow(DriverException::class, 'url');

        Http::assertNothingSent();
    })->with([
        'missing' => [null],
        'no scheme' => ['nas.test:5001'],
        'other scheme' => ['ftp://nas.test'],
    ]);

    it('uses the NAS address of each connection', function () {
        fakeChatApi();
        Http::fake(['other-nas.test/*' => Http::response(chatOk())]);

        chatDriver(['url' => 'https://other-nas.test/'])->sendMessage(chatThread(), 'Hello');

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://other-nas.test/webapi/entry.cgi');
    });

    it('lets Converse retry later when Chat reports posting too fast', function () {
        Http::fake(['nas.test:5001/*' => Http::response(['success' => false, 'error' => ['code' => 411, 'errors' => 'create post too fast']])]);

        try {
            chatDriver()->sendMessage(chatThread(), 'Hello');
            $this->fail('Expected a RateLimitedException.');
        } catch (RateLimitedException $exception) {
            expect($exception->retryAfter())->toBeGreaterThan(0)
                ->and($exception->getMessage())->not->toContain(CHAT_BOT_TOKEN);
        }
    });

    it('reads TLS verification from the connection', function (mixed $verify, bool|string $expected) {
        $driver = new class(['name' => 'synology-chat', 'verify' => $verify]) extends SynologyChatDriver
        {
            public function exposedTlsVerify(): bool|string
            {
                return $this->tlsVerify();
            }
        };

        expect($driver->exposedTlsVerify())->toBe($expected);
    })->with([
        'missing' => [null, true],
        'false' => [false, false],
        'string false' => ['false', false],
        'empty string' => ['', true],
        'CA bundle path' => ['/etc/ssl/nas.pem', '/etc/ssl/nas.pem'],
    ]);
});
