<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Models\Conversation;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Runs\RunEventWriter;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class WebDriver extends Driver
{
    public const int STREAM_VERSION = 1;

    /** @var array<string, RunEventWriter> */
    protected array $writers = [];

    public function verify(Request $request): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message>
     */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function runsTurnsAfterResponse(): bool
    {
        return match ($this->config['execution'] ?? 'auto') {
            'sync' => true,
            'queued' => false,
            default => ! isset($_SERVER['LARAVEL_OCTANE']),
        };
    }

    public function runTimeoutSeconds(): int
    {
        return (int) ($this->config['run_timeout'] ?? 600);
    }

    public function idleTimeoutSeconds(): int
    {
        return (int) ($this->config['idle_timeout'] ?? 30);
    }

    public function timeoutSeconds(): int
    {
        return $this->runTimeoutSeconds() + $this->idleTimeoutSeconds();
    }

    public function pollMilliseconds(): int
    {
        return (int) ($this->config['poll_milliseconds'] ?? 100);
    }

    public function followWindowMilliseconds(): int
    {
        return max(1, $this->idleTimeoutSeconds()) * 1000;
    }

    public function url(Bot $bot): string
    {
        return route("converse.{$this->connection()}.send", ['bot' => $bot->name()], false);
    }

    public function streamUrl(Bot $bot): string
    {
        return route("converse.{$this->connection()}.stream", ['bot' => $bot->name(), 'thread' => ':thread'], false);
    }

    public function createMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $events = $this->writers[$this->writerKey($thread)]
            ?? throw new DriverException("Connection [{$this->connection()}] only answers inside a browser turn.");

        $messageId = (string) Str::uuid7();

        foreach (TurnEvents::message($messageId, 'assistant', $this->text($content)) as $event) {
            $events->write($event);
        }

        return new SentMessage($thread, $messageId);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function writingTo(Thread $thread, RunEventWriter $events, Closure $callback): mixed
    {
        $key = $this->writerKey($thread);

        $this->writers[$key] = $events;

        try {
            return $callback();
        } finally {
            unset($this->writers[$key]);
        }
    }

    public function event(Bot $bot, Thread $thread, Chat $input, Authenticatable $user, ?string $messageId = null): Message|Command
    {
        [$command, $arguments] = $this->command((string) $input->message()?->content);

        if ($command === '' || $bot->handlerFor(Command::class) === null) {
            return $this->message($thread, $input, $user, $messageId);
        }

        return new Command($thread, $command, new User((string) $user->getAuthIdentifier()), $arguments, eventId: $messageId, isDirectMessage: true);
    }

    public function message(Thread $thread, Chat $input, Authenticatable $user, ?string $messageId = null): Message
    {
        return new Message(
            thread: $thread,
            text: (string) $input->message()?->content,
            user: new User((string) $user->getAuthIdentifier()),
            sentAt: Date::now()->toDateTimeImmutable(),
            isDirectMessage: true,
            id: $messageId,
        );
    }

    /**
     * @return array{string, string}
     */
    protected function command(string $text): array
    {
        if (! Str::startsWith($text, '/')) {
            return ['', ''];
        }

        $length = strcspn($text, " \t");

        return [Str::ltrim(substr($text, 0, $length), '/'), Str::trim(substr($text, $length))];
    }

    protected function writerKey(Thread $thread): string
    {
        return $thread->bot().'|'.$thread->encode();
    }

    protected function text(Card|Markdown|string $content): string
    {
        return match (true) {
            $content instanceof Card => $content->fallbackText(),
            $content instanceof Markdown => $content->content(),
            default => $content,
        };
    }

    /**
     * @return array{string, string|int}
     */
    public function participant(Authenticatable $user): array
    {
        return [Conversation::participantType($user), Conversation::participantKey($user)];
    }

    public function thread(Authenticatable $user, ?string $conversation, string $bot): Thread
    {
        return new Thread($this->connection(), implode(':', $this->participant($user)), $conversation, directMessage: true, bot: $bot);
    }
}
