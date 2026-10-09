<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;

beforeEach(function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Re: {$message->text()}");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('hands a first visit to a handler bot a fresh conversation', function (): void {
    $chat = Converse::chat('helper')->toArray();

    expect($chat['threadId'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($chat['messages'])->toBeEmpty()
        ->and($chat['offset'])->toBe(0);
});

it('hands a reload the handler conversation in order', function (): void {
    postWebTurn('first', 'helper');
    postWebTurn('second', 'helper', 'm2');

    $chat = Converse::chat('helper')->toArray();

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->map(fn (array $message): array => [$message['role'], $message['content']])->all())->toBe([
            ['user', 'first'],
            ['assistant', 'Re: first'],
            ['user', 'second'],
            ['assistant', 'Re: second'],
        ])
        ->and($chat['messages'][0]['id'])->toBe('m1')
        ->and($chat['interrupts'])->toBeEmpty();
});

it('stamps each handler message with the time it was stored', function (): void {
    Date::setTestNow('2026-09-25 10:00:00');

    postWebTurn('first', 'helper');

    expect(collect(Converse::chat('helper')->toArray()['messages'])->pluck('createdAt')->all())->toBe(['2026-09-25T10:00:00+00:00', '2026-09-25T10:00:00+00:00']);
});

it('picks the handler conversation the user wrote in last', function (): void {
    postWebTurn('older', 'helper', threadId: 'older');
    $this->travel(1)->minute();
    postWebTurn('newer', 'helper', 'm2', 'newer');

    expect(Converse::chat('helper')->toArray()['threadId'])->toBe('newer');
});

it('brings a handler conversation back as a snapshot once its log is gone', function (): void {
    postWebTurn('first', 'helper');

    ThreadEvent::query()->delete();

    $snapshot = serverSentEvents($this->get('/converse/helper/web/thread-1/stream?follow=0'))['events'][0]['payload'];

    expect($snapshot['type'])->toBe('MESSAGES_SNAPSHOT')
        ->and(collect($snapshot['messages'])->pluck('content')->all())->toBe(['first', 'Re: first']);
});

it("never hands one user another user's handler conversation", function (): void {
    postWebTurn('secret', 'helper');

    $this->actingAs(new GenericUser(['id' => 8]));

    $chat = Converse::chat('helper')->toArray();

    expect($chat['threadId'])->not->toBe('thread-1')
        ->and($chat['messages'])->toBeEmpty()
        ->and($this->get('/converse/helper/web/thread-1/stream?offset=0&follow=0')->streamedContent())->not->toContain('secret');
});

it('hands a reload the handler turn that was cancelled before it answered', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        app(RunStore::class)->finish(Run::query()->sole()->id, RunStatus::Cancelled);
    };

    $sent = postWebTurn('hello', 'helper');

    expect(app(RunStore::class)->status($sent->json('runId')))->toBe(RunStatus::Cancelled)
        ->and(app(RunStore::class)->lastEventSequence(webThread(bot: 'helper')))->toBeGreaterThan(0)
        ->and(Converse::chat('helper')->toArray()['offset'])->toBe(0);
});

it("knows the newest handler message is the bot's own reply", function (): void {
    postWebTurn('hi', 'helper');

    expect(app(WebTranscript::class)->newestUserMessageId(webThread(bot: 'helper')))->toBeNull();
});
