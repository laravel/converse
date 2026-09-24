<?php

declare(strict_types=1);

use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ShadowedListMessages;
use Laravel\Converse\Tests\Fixtures\ToolAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    ToolAgent::$declared = [];
    ToolAgent::$resolved = [];
    ToolAgent::$ran = null;
    Converse::fake();

    $this->mention = function (): void {
        Converse::incoming('support', new Message(
            new Thread('telegram', 'C1', 'T1'),
            'hello',
            new User('U1'),
            new DateTimeImmutable,
            isDirectMessage: true,
        ));
    };
});

it('gives the agent the default toolset without declaring it', function (): void {
    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'AddReaction', 'RemoveReaction',
        'Subscribe', 'Unsubscribe',
    ]);
});

it('keeps the tools the agent declares and injects each converse tool once', function (): void {
    ToolAgent::$declared = [SendEphemeralMessage::class, RemoveReaction::class];

    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'SendEphemeralMessage', 'RemoveReaction',
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'AddReaction',
        'Subscribe', 'Unsubscribe',
    ]);
});

it('drops the injected tools the bot excludes', function (): void {
    Converse::agent('support', ToolAgent::class)
        ->withoutTools([RemoveReaction::class, Subscribe::class])
        ->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'AddReaction', 'Unsubscribe',
    ]);
});

it('injects a converse tool only once when the agent declares one under the same name', function (): void {
    ToolAgent::$declared = [ShadowedListMessages::class];

    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages',
        'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'AddReaction', 'RemoveReaction',
        'Subscribe', 'Unsubscribe',
    ]);
});

it('keeps the agent serializable after injecting the tools', function (): void {
    Converse::agent('support', fn (): ToolAgent => new ToolAgent)->connection('telegram');

    ($this->mention)();

    expect(fn (): string => serialize(ToolAgent::$ran))->not->toThrow(Exception::class);
});

it('rejects excluding tools from a bot that has no agent', function (): void {
    Converse::bot('demo', MessageHandler::class)->withoutTools(RemoveReaction::class);
})->throws(InvalidBotException::class, 'has no agent');

it('rejects excluding something that is not a laravel AI tool', function (): void {
    Converse::agent('support', ToolAgent::class)->withoutTools(MessageHandler::class);
})->throws(InvalidBotException::class, 'cannot exclude');
