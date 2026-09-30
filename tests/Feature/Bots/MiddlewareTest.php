<?php

declare(strict_types=1);

use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class OnlyAllowedUsers
{
    /** @var array<int, string> */
    public static array $seen = [];

    public function handle(BotEvent $event, Closure $next): mixed
    {
        static::$seen[] = $event->user()->id();

        return $event->user()->id() === 'U1' ? $next($event) : null;
    }
}

function middlewareMessage(string $user, string $text = 'hello'): Message
{
    return Message::make(new Thread('telegram', 'C1', 'T1'), $text, new User($user), new DateTimeImmutable)->withDirectMessage();
}

beforeEach(function (): void {
    Converse::fake();
    OnlyAllowedUsers::$seen = [];
    MessageHandler::$callback = null;
    SupportAgent::fake(['Hello!']);
});

it('drops events a middleware does not pass along', function (): void {
    $handled = [];
    MessageHandler::$callback = function (Message $message) use (&$handled): void {
        $handled[] = $message->user()->id();
    };

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(OnlyAllowedUsers::class);

    Converse::incoming('support', middlewareMessage('U1'));
    Converse::incoming('support', middlewareMessage('U2'));

    expect($handled)->toBe(['U1'])
        ->and(OnlyAllowedUsers::$seen)->toBe(['U1', 'U2']);
});

it('gates the agent behind middleware', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram')->middleware(OnlyAllowedUsers::class);

    Converse::incoming('support', middlewareMessage('U2'));

    SupportAgent::assertNeverPrompted();

    Converse::incoming('support', middlewareMessage('U1'));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));
});

it('passes the event a middleware returns downstream', function (): void {
    $seen = null;
    MessageHandler::$callback = function (Message $message) use (&$seen): void {
        $seen = $message->text();
    };

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(
        fn (Message $message, Closure $next) => $next($message->withText(strtoupper($message->text()))),
        fn (Message $message, Closure $next) => $next($message->withText($message->text().'!')),
    );

    Converse::incoming('support', middlewareMessage('U1'));

    expect($seen)->toBe('HELLO!');
});

it('applies middleware to every event type', function (): void {
    $commands = 0;
    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(function (BotEvent $event, Closure $next) use (&$commands): null {
        $commands += $event instanceof Command ? 1 : 0;

        return null;
    });

    Converse::incoming('support', new Command(new Thread('telegram', 'C1', 'T1'), 'status', new User('U1')));

    expect($commands)->toBe(1);
});
