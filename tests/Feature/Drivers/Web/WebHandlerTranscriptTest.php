<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;

beforeEach(function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Re: {$message->text()}");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

function talkToHandler(string $id, string $text, string $threadId = 'thread-1'): TestResponse
{
    return test()->postJson('/converse/helper/web', ['threadId' => $threadId, 'messages' => [['id' => $id, 'role' => 'user', 'content' => $text]]]);
}

it('hands a first visit to a handler bot a fresh conversation', function (): void {
    $chat = Converse::chat('helper');

    expect($chat['threadId'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($chat['messages'])->toBe([])
        ->and($chat['resume'])->toBeNull();
});

it('hands a reload the handler conversation in order', function (): void {
    talkToHandler('m1', 'first');
    talkToHandler('m2', 'second');

    $chat = Converse::chat('helper');

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->map(fn (array $message): array => [$message['role'], $message['content']])->all())->toBe([
            ['user', 'first'],
            ['assistant', 'Re: first'],
            ['user', 'second'],
            ['assistant', 'Re: second'],
        ])
        ->and($chat['messages'][0]['id'])->toBe('m1')
        ->and($chat['interrupts'])->toBe([]);
});

it('stamps each handler message with the time it was stored', function (): void {
    Date::setTestNow('2026-09-25 10:00:00');

    talkToHandler('m1', 'first');

    expect(collect(Converse::chat('helper')['messages'])->pluck('createdAt')->all())->toBe(['2026-09-25T10:00:00+00:00', '2026-09-25T10:00:00+00:00']);
});

it('picks the handler conversation the user wrote in last', function (): void {
    talkToHandler('m1', 'older', 'older');
    $this->travel(1)->minute();
    talkToHandler('m2', 'newer', 'newer');

    expect(Converse::chat('helper')['threadId'])->toBe('newer');
});

it('brings a handler conversation back as a snapshot once its log is gone', function (): void {
    talkToHandler('m1', 'first');

    RunEvent::query()->delete();

    $stream = $this->get('/converse/helper/web/thread-1/stream')->streamedContent();
    $snapshot = json_decode(Str::after(explode("\n\n", $stream)[1], 'data: '), true);

    expect($snapshot['type'])->toBe('MESSAGES_SNAPSHOT')
        ->and(collect($snapshot['messages'])->pluck('content')->all())->toBe(['first', 'Re: first']);
});

it("never hands one user another user's handler conversation", function (): void {
    talkToHandler('m1', 'secret');

    $this->actingAs(new GenericUser(['id' => 8]));

    $chat = Converse::chat('helper');

    expect($chat['threadId'])->not->toBe('thread-1')
        ->and($chat['messages'])->toBe([])
        ->and($this->get('/converse/helper/web/thread-1/stream')->streamedContent())->not->toContain('secret');
});

it('hands a reload the handler turn that was cancelled before it answered', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        app(RunStore::class)->finish(Run::query()->sole()->id, RunStatus::Cancelled);
    };

    $sent = talkToHandler('m1', 'hello');

    RunEvent::query()->create(['run_id' => $sent->json('runId'), 'sequence' => 99, 'payload' => ['type' => 'RUN_CANCELLED']]);

    expect(Converse::chat('helper')['resume'])->toBe(['threadId' => 'thread-1', 'runId' => $sent->json('runId')]);
});

it("knows the newest handler message is the bot's own reply", function (): void {
    talkToHandler('m1', 'hi');

    expect(app(WebTranscript::class)->newestUserMessageId(webThread(bot: 'helper')))->toBeNull();
});
