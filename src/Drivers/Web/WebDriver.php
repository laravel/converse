<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\SupportsStreamMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Concerns\RendersApprovalCards;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Markdown;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class WebDriver extends Driver implements SupportsStreamMessages, SupportsUpdateStatuses
{
    use RendersApprovalCards;

    public const string CONNECTION = 'web';

    public static function channel(string $user, string $conversation): string
    {
        return "{$user}:{$conversation}";
    }

    public function verify(Request $request): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Command>
     */
    public function events(array $payload): iterable
    {
        $user = new User((string) data_get($payload, 'user'));
        $conversation = (string) data_get($payload, 'conversation');
        $thread = new Thread($this->connection(), static::channel($user->id(), $conversation), directMessage: true);

        if (data_get($payload, 'action.id') !== null) {
            yield new Action(
                thread: $thread,
                actionId: (string) data_get($payload, 'action.id'),
                user: $user,
                value: data_get($payload, 'action.value') === null ? null : (string) data_get($payload, 'action.value'),
                isDirectMessage: true,
            );

            return;
        }

        $text = (string) data_get($payload, 'text', '');

        [$command, $arguments] = $this->command($text);

        if ($command !== '') {
            yield new Command($thread, $command, $user, $arguments, isDirectMessage: true);

            return;
        }

        yield new Message(
            thread: $thread,
            text: $text,
            user: $user,
            sentAt: Date::now()->toDateTimeImmutable(),
            isDirectMessage: true,
            id: (string) (data_get($payload, 'id') ?: Str::uuid()),
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function command(string $text): array
    {
        if (! Str::startsWith($text, '/')) {
            return ['', ''];
        }

        $length = strcspn($text, " \t");

        return [Str::ltrim(substr($text, 0, $length), '/'), Str::trim(substr($text, $length))];
    }

    public function createMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $content = $content instanceof Card
                ? Container::getInstance()->make(CallbackRegistry::class)->register($content)
                : $content;

            $id = (string) Str::uuid();

            $this->send($thread, 'message', ['id' => $id] + CardRenderer::render($content));

            return new SentMessage($thread, $id);
        });
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        $label = $status instanceof ThreadStatus ? $status->value : $status ?? ThreadStatus::Thinking->value;

        if ($label !== '') {
            $this->send($thread, 'status', ['label' => $label]);
        }
    }

    public function streamMessage(Thread $thread, string $delta): void
    {
        $this->send($thread, 'delta', ['text' => $delta]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function send(Thread $thread, string $event, array $data): void
    {
        $stream = Container::getInstance()->make(WebStream::class);

        if ($stream->owns($thread)) {
            $stream->send($event, $data);
        }
    }
}
