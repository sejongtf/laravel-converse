<?php

declare(strict_types=1);

namespace Sejongtf\LaravelConverse\Drivers\SynologyChat;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\KeysAccounts;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Contracts\Drivers\TreatsDirectMessagesAsMentions;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\Concerns\ConfiguresSynologyChatBot;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\Support\FileUrl;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\Support\TextChunker;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\Support\Tokens;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\Support\Value;
use Sejongtf\LaravelConverse\Drivers\SynologyChat\WebApi\Client;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Synology Chat 챗봇용 Converse 드라이버.
 *
 * `SYNO.Chat.External` 은 DSM 로그인 없이 봇 토큰만으로 부를 수 있으므로 연결 설정의 NAS 주소(`url`)와
 * 봇 토큰만 있으면 된다. 웹훅 해석은 `EventFactory`, 버튼 게시물 캐시는 `ButtonPosts`, HTTP 와 오류
 * 처리는 `WebApi\Client` 가 맡고, 이 클래스는 Converse 계약을 잇기만 한다.
 *
 * 챗봇은 `user_ids` 로만 보낼 수 있으므로 모든 Thread 는 사용자와의 1:1 대화이고, 채널 ID 가 곧
 * 사용자 ID 다. Thread ID 가 있으면 그 스레드에 답글로 보낸다.
 *
 * `ConverseManager` 는 만든 드라이버를 캐시해 Octane 요청·큐 잡을 넘어 쓰므로 이 인스턴스는 설정
 * 말고는 아무것도 들고 있지 않는다. 협력 객체는 호출마다 설정에서 새로 만든다. 사용자 목록도
 * 메모이즈하지 않는다.
 *
 * 로그를 쓰거나 이벤트를 발행하지 않는다. 반환하거나 `DriverException` 을 던진다.
 *
 * @see https://kb.synology.com/en-global/DSM/help/Chat/chat_integration?version=7
 */
class SynologyChatDriver extends Driver implements KeysAccounts, ProvidesSetup, ReceivesWebhooks, SupportsCreateInlineResponses, SupportsDownloadAttachments, SupportsFindUsers, SupportsGetUsers, SupportsOpenDirectMessages, SupportsSendAttachments, SupportsUpdateStatuses, TreatsDirectMessagesAsMentions
{
    use ConfiguresSynologyChatBot;

    /** 드라이버 이름이자 카드 렌더러의 플랫폼 키(`withRaw()`, `CallbackRegistry`). */
    public const string DRIVER = 'synology-chat';

    /** Chat 서버가 받는 메시지 최대 길이(넘으면 `msg too long`). 연결 설정 `max_length` 로 바꾼다. */
    public const int MAX_TEXT_LENGTH = 2000;

    /** WebAPI 호출 제한 시간(초). 연결 설정 `timeout` 으로 바꾼다. */
    public const int TIMEOUT = 30;

    public function verify(Request $request): bool
    {
        return $this->inbound()->accepts($this->requestPayload($request));
    }

    /**
     * 버튼 클릭에는 버튼을 지운 원래 게시물을 응답해 Chat 이 게시물을 고치게 한다.
     *
     * 응답을 돌려주면 Converse 컨트롤러가 이벤트 잡을 넣지 않으므로 같은 `HandleInboundEvent` 를 직접
     * 넣는다. 캐시에 본문이 없으면 게시물 내용을 잃지 않도록 `null` 을 돌려주고, 그러면 컨트롤러가
     * 평소대로 빈 응답을 보내고 잡을 넣는다.
     */
    public function createInlineResponse(Request $request): ?Response
    {
        $bot = $request->route('bot');

        if (! $request->isMethod('POST') || ! is_string($bot)) {
            return null;
        }

        $payload = $this->requestPayload($request);
        $receipt = $this->lifecycleMessage('received');

        if ($receipt !== null) {
            defer(fn () => $this->sendReceipt($payload, $receipt));
        }

        $interactive = EventFactory::interactive($payload);

        if ($interactive === null || $this->inbound()->action($interactive) === null) {
            return null;
        }

        $post = $this->buttonPosts()->answer($interactive);

        if ($post === null) {
            return null;
        }

        HandleInboundEvent::dispatch($bot, $this->connection(), $payload);

        return response()->json($post, options: JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<Message|Command|Action>
     */
    public function events(array $payload): iterable
    {
        return $this->inbound()->events($payload);
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $payload = match (true) {
                $content instanceof Card => CardRenderer::render($content),
                $content instanceof Markdown => ['text' => MarkdownRenderer::render($content->content())],
                default => ['text' => $content],
            };

            return $this->sendChunked($thread, $payload);
        });
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $attachment, $caption): SentMessage {
            $text = match (true) {
                $caption === null => '',
                $caption instanceof Card => $caption->fallbackText(),
                $caption instanceof Markdown => MarkdownRenderer::render($caption->content()),
                default => $caption,
            };

            return $this->send($thread, ['text' => $text, 'file_url' => FileUrl::for($attachment, static::DRIVER)]);
        });
    }

    /**
     * 처리를 시작할 때(`null`, `Thinking`) 설정의 `processing_started` 문구를 그 Thread 에 보낸다.
     *
     * Chat 에는 봇 토큰으로 쓸 수 있는 타이핑 표시나 반응이 없어 게시물로 알린다. 지울 수 없는 게시물이므로
     * 도구를 부를 때마다 오는 문자열 상태는 무시하고, 한 번 실행에 하나만 보낸다(`StatusNotices`). `Idle` 은
     * 그 표시만 지운다. 문구가 설정되지 않았으면 아무것도 하지 않는다.
     */
    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        $text = $this->statusMessage();

        if ($text === null) {
            return;
        }

        if ($status === ThreadStatus::Idle) {
            $this->statusNotices()->release($thread);

            return;
        }

        if (is_string($status) || ! $this->statusNotices()->claim($thread)) {
            return;
        }

        $this->sendNotice($thread, $text);
    }

    /**
     * 사용자가 봇에게 보낸 파일을 봇 토큰으로 받는다. 첨부 ID 는 게시물 ID 다.
     */
    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $postId = Value::id($attachment->id());

        if ($postId === null) {
            throw new AttachmentException('The Synology Chat attachment is missing a post ID.');
        }

        try {
            return $this->api()->downloadPostFile((int) $postId, $maxBytes, $timeout);
        } catch (DriverException $exception) {
            throw new AttachmentException(
                "Failed to download the attachment for Synology Chat post [{$postId}]. {$exception->getMessage()}",
                (int) $exception->getCode(),
                $exception,
            );
        }
    }

    public function openDirectMessage(string $recipient): Thread
    {
        $userId = Value::id($recipient) ?? $this->findUser($recipient)?->id();

        if ($userId === null) {
            throw new DriverException("Could not find Synology Chat user [{$recipient}]. Check the user ID or username.");
        }

        return new Thread($this->connection(), $userId, directMessage: true);
    }

    public function getUser(string $id): ?User
    {
        $id = Value::id($id);

        if ($id === null) {
            return null;
        }

        foreach ($this->users() as $user) {
            if (Value::id($user['user_id'] ?? null) === $id) {
                return $this->chatUser($user);
            }
        }

        return null;
    }

    /**
     * DSM 사용자 이름은 대소문자를 가리지 않는다. 앞의 `@` 는 무시한다.
     */
    public function findUser(string $username): ?User
    {
        $username = ltrim(trim($username), '@');

        if ($username === '') {
            return null;
        }

        foreach ($this->users() as $user) {
            $candidate = Value::string($user['username'] ?? null);

            if ($candidate !== null && strcasecmp($candidate, $username) === 0) {
                return $this->chatUser($user);
            }
        }

        return null;
    }

    /**
     * 연결 계정의 키는 Synology Chat 사용자 ID 다. 사용자 이름은 바뀔 수 있으므로 쓰지 않는다.
     */
    public function accountKey(User $user): ?string
    {
        return Value::id($user->id());
    }

    /**
     * 사용자 ID 를 알면 Chat 의 멘션 문법 `@u:<user_id>` 를 쓴다. 모르면 `@사용자이름` 을 쓰고,
     * Chat 서버가 메시지를 만들 때 이를 `@u:<user_id>` 로 바꾼다. 어느 쪽이든 앞에 공백이 있어야 한다.
     */
    public function mention(User|string $user): Markdown
    {
        $id = Value::id($user instanceof User ? $user->id() : $user);

        if ($id !== null) {
            return Markdown::make("@u:{$id}");
        }

        return Markdown::make('@'.($user instanceof User ? ($user->username() ?? $user->id()) : $user));
    }

    /**
     * 긴 텍스트는 나눠 보내고, 버튼·첨부 등 나머지 payload 는 마지막 조각에만 붙인다.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function sendChunked(Thread $thread, array $payload): SentMessage
    {
        $chunks = TextChunker::split((string) ($payload['text'] ?? ''), $this->maxLength());
        $last = array_key_last($chunks);

        foreach ($chunks as $index => $chunk) {
            $sent = $this->send($thread, $index === $last ? ['text' => $chunk] + $payload : ['text' => $chunk]);
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function send(Thread $thread, array $payload): SentMessage
    {
        $userId = Value::id($thread->channel()->id());

        if ($userId === null) {
            throw new DriverException("Invalid user ID [{$thread->channel()->id()}] for a Synology Chat conversation. Bots can only send direct messages to individual users.");
        }

        // 수신자가 한 명이므로 스레드 답글이 된다(여럿이면 `cannot set threadID and broadcast`).
        $target = ['user_ids' => [(int) $userId]];
        $threadId = Value::id($thread->id());

        if ($threadId !== null) {
            $target['thread_id'] = (int) $threadId;
        }

        $payload = $target + array_filter($payload, fn (mixed $value): bool => $value !== null);

        $data = $this->api()->chatbot($payload);
        $postId = data_get($data, "succ.user_id_post_map.{$userId}");

        // 수신자별 실패(권한 없음, 차단 등)는 호출이 성공한 채 `fail` 에만 담긴다.
        if (! is_scalar($postId) && ! empty($data['fail'])) {
            $detail = json_encode($data['fail'], JSON_UNESCAPED_UNICODE);

            throw new DriverException("Failed to send a message to Synology Chat user [{$userId}] ({$detail}). Check that the bot has permission to message this user.");
        }

        if (is_scalar($postId)) {
            $this->buttonPosts()->remember((string) $postId, $payload);
        }

        return new SentMessage($thread, is_scalar($postId) ? (string) $postId : (string) Str::uuid(), $data);
    }

    /**
     * 봇에게 보이는 사용자 목록. 삭제된 사용자는 뺀다.
     *
     * @return list<array<string, mixed>>
     */
    protected function users(): array
    {
        return array_values(array_filter(
            $this->api()->userList(),
            fn (array $user): bool => empty($user['deleted']),
        ));
    }

    /**
     * @param  array<string, mixed>  $user
     */
    protected function chatUser(array $user): User
    {
        $username = Value::string($user['username'] ?? null);

        return new User(
            (string) Value::id($user['user_id'] ?? null),
            name: Value::string($user['nickname'] ?? null) ?? $username,
            username: $username,
            isBot: ($user['type'] ?? null) === 'bot',
        );
    }

    protected function api(): ExternalApi
    {
        $url = Client::baseUrl(Value::string($this->config['url'] ?? null));

        if ($url === null) {
            throw new DriverException("Synology Chat connection [{$this->connection()}] requires a valid HTTP or HTTPS url. Set it to the address of the NAS running Synology Chat, such as https://nas.example.com:5001.");
        }

        return new ExternalApi(new Client($url, $this->botToken(), $this->tlsVerify(), $this->timeout()));
    }

    protected function inbound(): EventFactory
    {
        return new EventFactory(
            $this->connection(),
            Tokens::from([$this->token('bot_token')]),
            Tokens::from($this->config['slash_tokens'] ?? []),
            $this->buttonPosts(),
        );
    }

    protected function buttonPosts(): ButtonPosts
    {
        return new ButtonPosts($this->connection(), Value::string($this->config['cache_store'] ?? null));
    }

    protected function statusNotices(): StatusNotices
    {
        return new StatusNotices($this->connection(), Value::string($this->config['cache_store'] ?? null));
    }

    protected function statusMessage(): ?string
    {
        return $this->lifecycleMessage('processing_started');
    }

    private function lifecycleMessage(string $stage): ?string
    {
        $messages = $this->config['lifecycle_messages'] ?? null;
        $message = is_array($messages) ? ($messages[$stage] ?? null) : null;

        return is_string($message) ? Value::string($message) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendReceipt(array $payload, string $text): void
    {
        $event = $this->inbound()->events($payload)[0] ?? null;

        if ($event === null) {
            return;
        }

        $thread = $event->thread();
        $eventId = $event->eventId();
        $notices = $this->statusNotices();

        if ($eventId !== null && ! $notices->claim($thread, $eventId)) {
            return;
        }

        try {
            $this->sendNotice($thread, $text);
        } catch (Throwable $exception) {
            if ($eventId !== null) {
                $notices->release($thread, $eventId);
            }

            throw $exception;
        }
    }

    private function sendNotice(Thread $thread, string $text): void
    {
        $this->forThread($thread, fn (): SentMessage => $this->send($thread, ['text' => $text]));
    }

    protected function botToken(): string
    {
        $token = $this->token('bot_token');

        if ($token === '') {
            throw new DriverException("Synology Chat connection [{$this->connection()}] is missing the bot_token setting.");
        }

        return $token;
    }

    /**
     * TLS 인증서 검증. `false` 로 끄거나 CA 번들 경로를 줄 수 있다. 비어 있으면 검증한다.
     */
    protected function tlsVerify(): bool|string
    {
        $verify = $this->config['verify'] ?? true;

        if (is_string($verify) && trim($verify) !== '') {
            return filter_var(trim($verify), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? trim($verify);
        }

        return is_bool($verify) ? $verify : true;
    }

    protected function timeout(): int
    {
        $timeout = $this->config['timeout'] ?? null;

        return is_numeric($timeout) && (int) $timeout > 0 ? (int) $timeout : static::TIMEOUT;
    }

    protected function maxLength(): int
    {
        $max = $this->config['max_length'] ?? null;

        return is_numeric($max) && (int) $max > 0 ? (int) $max : static::MAX_TEXT_LENGTH;
    }

    /**
     * @return array<string, mixed>
     */
    protected function requestPayload(Request $request): array
    {
        return $request->isJson() ? $request->json()->all() : (array) $request->post();
    }
}
