<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Ai\Models\Conversation;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class WebDriver extends Driver
{
    public const int STREAM_VERSION = 1;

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
        throw new DriverException("Connection [{$this->connection()}] only answers inside a browser turn.");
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
