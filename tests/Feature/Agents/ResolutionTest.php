<?php

declare(strict_types=1);

use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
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

    Converse::incoming('support', new Message(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));
});

it('returns the existing agent bot when it is registered again identically', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->connection('telegram');

    expect(Converse::agent('support', SupportAgent::class))->toBe($bot);
});

it('returns the existing agent bot when the same handler is attached again', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->withHandler(MessageHandler::class)->connection('telegram');

    expect(Converse::agent('support', SupportAgent::class)->withHandler(MessageHandler::class))->toBe($bot);
});

it('rejects a second handler on an agent bot', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->withHandler(MessageHandler::class)
        ->withHandler(ReactionHandler::class);
})->throws(InvalidBotException::class, 'already has a handler');

it('rejects a different agent for an existing bot', function (): void {
    Converse::agent('support', SupportAgent::class);
    Converse::agent('support', MemoryAgent::class);
})->throws(InvalidBotException::class, 'already been registered with a different handler');

it('rejects an agent attached to an agent bot as its handler', function (): void {
    Converse::agent('support', SupportAgent::class)->withHandler(MemoryAgent::class);
})->throws(InvalidBotException::class, 'may not register an agent');

it('throws when the resolver hands back something that is not an agent', function (): void {
    Converse::agent('support', fn (): object => new stdClass)->connection('telegram');

    Converse::incoming('support', new Message(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));
})->throws(AgentException::class, 'did not resolve a Laravel AI agent');

it('exposes how the bot resolves its agent', function (): void {
    $resolver = fn (): SupportAgent => new SupportAgent;

    expect(Converse::agent('support', $resolver)->agentResolver())->toBe($resolver)
        ->and(Converse::agent('docs', SupportAgent::class)->agentResolver())->toBe(SupportAgent::class)
        ->and(Converse::bot('plain', MessageHandler::class)->agentResolver())->toBeNull();
});

it('resolves the agent with the parameters it is given', function (): void {
    $bot = Converse::agent('support', fn (string $tenant): SupportAgent => $tenant === 'acme' ? new SupportAgent : throw new RuntimeException('Wrong tenant.'));

    expect($bot->resolveAgent(['tenant' => 'acme']))->toBeInstanceOf(SupportAgent::class);
});

it('refuses to resolve an agent for a bot without one', function (): void {
    Converse::bot('plain', MessageHandler::class)->resolveAgent();
})->throws(ShouldNotHappenException::class, 'Bot [plain] has no agent.');

it("knows the class of the bot's agent", function (): void {
    expect(Converse::agent('support', SupportAgent::class)->agentClass())->toBe(SupportAgent::class)
        ->and(Converse::agent('docs', fn (): SupportAgent => new SupportAgent)->agentClass())->toBe(SupportAgent::class);
});
