<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Converse::fake();

    $this->router = app(EventRouter::class);
    $this->thread = new Thread('slack', 'C1', 'T1');
});

function routedMessage(Thread $thread, bool $directMessage = false, bool $mention = false): Message
{
    return Message::make($thread, 'hi', new User('U1'), new DateTimeImmutable)->withMention($mention)->withDirectMessage($directMessage);
}

it('answers a message a handler slot matches', function (): void {
    expect($this->router->answers(Converse::bot('messages', MessageHandler::class)->connection('slack'), routedMessage($this->thread), $this->thread))->toBeTrue()
        ->and($this->router->answers(Converse::bot('fallback', FallbackHandler::class)->connection('slack'), routedMessage($this->thread), $this->thread))->toBeTrue();
});

it('answers a message the agent takes', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->connection('slack');

    expect($this->router->answers($bot, routedMessage($this->thread, directMessage: true), $this->thread))->toBeTrue()
        ->and($this->router->answers($bot, routedMessage($this->thread), $this->thread))->toBeFalse();
});

it('does not answer a message nothing handles', function (): void {
    expect($this->router->answers(Converse::bot('reactions', ReactionHandler::class)->connection('slack'), routedMessage($this->thread, directMessage: true), $this->thread))->toBeFalse();
});

it('never subscribes the thread while it only checks', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->connection('slack');

    expect($this->router->answers($bot, routedMessage($this->thread, mention: true), $this->thread))->toBeTrue()
        ->and($this->thread->isSubscribed())->toBeFalse();
});
