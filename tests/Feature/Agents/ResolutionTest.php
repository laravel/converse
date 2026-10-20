<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User as AuthUser;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    SupportAgent::$instances = 0;
    SupportAgent::fake(['Hello!', 'Welcome back!']);
    $this->converse = Converse::fake();
});

it('resolves tenant-specific agents from a closure', function (): void {
    Converse::agent('support', fn (Message $message, Thread $thread): SupportAgent => new SupportAgent)
        ->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));
});

it('hands a webhook agent closure no participant', function (): void {
    $participants = [];

    Converse::agent('support', function (?Authenticatable $participant) use (&$participants): SupportAgent {
        $participants[] = $participant;

        return new SupportAgent;
    })->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    expect($participants)->toBe([null]);
});

it('fails loudly when a webhook agent closure requires a participant', function (Closure $resolver, string $type): void {
    Converse::agent('support', $resolver)->connection('telegram');

    expect(fn () => Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage()))->toThrow(TypeError::class, "must be of type {$type}, null given");
})->with([
    'an interface' => [fn (Authenticatable $participant): SupportAgent => new SupportAgent, Authenticatable::class],
    'a model the container could build' => [fn (AuthUser $participant): SupportAgent => new SupportAgent, AuthUser::class],
]);

it('returns the existing agent bot when it is registered again identically', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->connection('telegram');

    expect(Converse::agent('support', SupportAgent::class))->toBe($bot);
});

it('returns the existing agent bot when the same handler is attached again', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->handler(MessageHandler::class)->connection('telegram');

    expect(Converse::agent('support', SupportAgent::class)->handler(MessageHandler::class))->toBe($bot);
});

it('lists the agent ahead of its handler without accumulating it', function (): void {
    $bot = Converse::agent('support', SupportAgent::class);

    $bot->handlers();

    expect($bot->handler(MessageHandler::class)->handlers()->all())->toBe([SupportAgent::class, MessageHandler::class])
        ->and(Converse::bot('support', SupportAgent::class, MessageHandler::class))->toBe($bot);
});

it('rejects a second handler on an agent bot', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->handler(MessageHandler::class)
        ->handler(ReactionHandler::class);
})->throws(InvalidBotException::class, 'already has a handler');

it('rejects a different agent for an existing bot', function (): void {
    Converse::agent('support', SupportAgent::class);
    Converse::agent('support', MemoryAgent::class);
})->throws(InvalidBotException::class, 'already been registered with a different handler');

it('rejects an agent attached to an agent bot as its handler', function (): void {
    Converse::agent('support', SupportAgent::class)->handler(MemoryAgent::class);
})->throws(InvalidBotException::class, 'may not register an agent');

it('throws when the resolver hands back something that is not an agent', function (): void {
    Converse::agent('support', fn (): object => new stdClass)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());
})->throws(AgentException::class, 'did not resolve a Laravel AI agent');
