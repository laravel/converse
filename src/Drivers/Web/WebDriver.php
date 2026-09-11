<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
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

            $stream = $this->streamFor($thread);
            $card = $content instanceof Card ? CardRenderer::render($content) : null;

            return new SentMessage($thread, $stream?->deliver($this->fallback($content), $card) ?? (string) Str::uuid());
        });
    }

    public function requestApproval(Thread $thread, Approval $approval): SentMessage
    {
        $tool = $approval->tools()->first();

        $this->streamFor($thread)?->interrupt(array_filter([
            'id' => $approval->token(),
            'toolCallId' => $tool?->id(),
            'reason' => $approval->summary(),
            'message' => $tool?->reason(),
            'metadata' => array_filter([
                'kind' => 'tool_approval',
                'toolName' => $tool?->name(),
                'input' => $tool?->arguments(),
                'tools' => $approval->tools()->map(fn (ApprovalTool $each): array => $each->toArray())->all(),
            ], fn (mixed $value): bool => $value !== null && $value !== []),
        ], fn (mixed $value): bool => $value !== null));

        return new SentMessage($thread, $approval->token());
    }

    /**
     * @param  array<string, bool>  $decisions
     */
    public function resolveApproval(Thread $thread, SentMessage $request, array $decisions): SentMessage
    {
        return $request;
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        $label = $status instanceof ThreadStatus ? $status->value : $status ?? ThreadStatus::Thinking->value;

        if ($label !== '') {
            $this->streamFor($thread)?->custom('converse.status', ['label' => $label]);
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    public function stream(Thread $thread, array $event): void
    {
        $this->streamFor($thread)?->part($event);
    }

    protected function fallback(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? $content->fallbackText() : (string) $content;
    }

    protected function streamFor(Thread $thread): ?WebStream
    {
        $stream = Container::getInstance()->make(WebStream::class);

        return $stream->owns($thread) ? $stream : null;
    }
}
