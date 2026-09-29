<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Container\Container;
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
use Laravel\Converse\Contracts\Drivers\TreatsDirectMessagesAsMentions;
use Laravel\Converse\Contracts\ProvidesConverseUser;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class WebDriver extends Driver implements TreatsDirectMessagesAsMentions
{
    public const string ID_PATTERN = '[A-Za-z0-9_-]{1,64}';

    /**
     * @internal
     *
     * @return array<string, array<string, mixed>>
     */
    public static function connections(): array
    {
        return collect((array) config('converse.connections'))
            ->filter(fn (mixed $config): bool => is_array($config) && ($config['driver'] ?? null) === 'web')
            ->all();
    }

    /** @internal */
    public static function isWebConnection(string $name): bool
    {
        return array_key_exists($name, static::connections());
    }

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

    /** @internal */
    public function options(): WebChatOptions
    {
        return WebChatOptions::fromConfig($this->config);
    }

    /** @internal */
    public function url(Bot $bot): string
    {
        return route("converse.{$this->connection()}.send", ['bot' => $bot->name()], false);
    }

    /** @internal */
    public function streamUrl(Bot $bot): string
    {
        return route("converse.{$this->connection()}.stream", ['bot' => $bot->name(), 'thread' => ':thread'], false);
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $events = Container::getInstance()->make(RunWriters::class)->for($thread)
            ?? throw new DriverException("Connection [{$this->connection()}] only answers inside a browser turn.");

        $messageId = (string) Str::uuid7();

        foreach (TurnEvents::message($messageId, 'assistant', $this->text($content)) as $event) {
            $events->write($event);
        }

        return new SentMessage($thread, $messageId);
    }

    /** @internal */
    public function event(Bot $bot, Thread $thread, Chat $input, Authenticatable $user, ?string $messageId = null): Message|Command
    {
        $text = (string) $input->message()?->content;

        if (! $this->isCommand($text) || $bot->handlerFor(Command::class) === null) {
            return $this->message($thread, $text, $user, $messageId);
        }

        $length = strcspn($text, " \t");

        return new Command(
            thread: $thread,
            command: Str::ltrim(substr($text, 0, $length), '/'),
            user: $this->user($user),
            text: Str::trim(substr($text, $length)),
            eventId: $messageId,
            isDirectMessage: true,
        );
    }

    /**
     * @internal
     *
     * @return array{string, string|int}
     */
    public function participant(Authenticatable $user): array
    {
        return [Conversation::participantType($user), Conversation::participantKey($user)];
    }

    /** @internal */
    public function thread(Authenticatable $user, ?string $conversation, string $bot): Thread
    {
        return new Thread($this->connection(), implode(':', $this->participant($user)), $conversation, directMessage: true, bot: $bot);
    }

    protected function message(Thread $thread, string $text, Authenticatable $user, ?string $messageId): Message
    {
        return new Message(
            thread: $thread,
            text: $text,
            user: $this->user($user),
            sentAt: Date::now()->toDateTimeImmutable(),
            isDirectMessage: true,
            id: $messageId,
        );
    }

    protected function user(Authenticatable $user): User
    {
        if ($user instanceof ProvidesConverseUser) {
            return $user->toConverseUser();
        }

        return new User((string) $user->getAuthIdentifier());
    }

    protected function isCommand(string $text): bool
    {
        return Str::startsWith($text, '/') && strcspn($text, " \t") > 1;
    }

    protected function text(Card|Markdown|string $content): string
    {
        return match (true) {
            $content instanceof Card => $content->fallbackText(),
            $content instanceof Markdown => $content->content(),
            default => $content,
        };
    }
}
