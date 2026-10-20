<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $this->skipped = ['attachments', 'clearStatus', 'client', 'driver', 'isSubscribed', 'messages', 'meta', 'platform', 'wasStartedByBot', 'subscribe', 'unsubscribe', 'updateStatus', 'users'];
});

function storedThread(Thread $thread, bool $directMessage = false, string $bot = 'demo'): ThreadModel
{
    app(ConversationStore::class)->queueUserMessage(Message::make(
        thread: $thread->withBot($bot),
        text: 'Hello',
        user: new User('U1', 'Uma', 'uma'),
        sentAt: new DateTimeImmutable('2026-08-09T10:20:30.123456+00:00'),
    )->withDirectMessage($directMessage)->withId('10'));

    return ThreadModel::query()->sole();
}

it('rebuilds the whole thread api from its row', function (): void {
    $thread = new Thread('fake', 'C1', 'T1', directMessage: true, bot: 'demo');

    expect(eventApi(storedThread($thread, directMessage: true)->toThread(), $this->skipped))->toBe(eventApi($thread, $this->skipped));
});

it('rebuilds a channel thread from its row', function (): void {
    $thread = new Thread('fake', 'C1', 'T1', bot: 'demo');

    expect(eventApi(storedThread($thread)->toThread(), $this->skipped))->toBe(eventApi($thread, $this->skipped));
});

it('rebuilds a thread pointed at a whole channel from its row', function (): void {
    $thread = new Thread('fake', 'C1', bot: 'demo');

    $restored = storedThread($thread)->toThread();

    expect(eventApi($restored, $this->skipped))->toBe(eventApi($thread, $this->skipped))
        ->and($restored->id())->toBeNull();
});

it('rebuilds identifiers that carry the separator from its row', function (): void {
    $thread = new Thread('fake', 'C:1', 'T:1', bot: 'demo');

    $restored = storedThread($thread)->toThread();

    expect(eventApi($restored, $this->skipped))->toBe(eventApi($thread, $this->skipped))
        ->and($restored->channel()->id())->toBe('C:1')
        ->and($restored->id())->toBe('T:1');
});

it('rebuilds the whole channel api from its row', function (): void {
    $thread = new Thread('fake', 'C1', 'T1', directMessage: true, bot: 'demo');

    expect(eventApi(storedThread($thread, directMessage: true)->toThread()->channel()))->toBe(eventApi($thread->channel()));
});

it('rebuilds threads that no bot owns from their row', function (): void {
    $thread = new Thread('fake', 'C1', 'T1');

    app(ConversationStore::class)->subscribe($thread);

    expect(eventApi(ThreadModel::query()->sole()->toThread(), $this->skipped))->toBe(eventApi($thread, $this->skipped))
        ->and(ThreadModel::query()->sole()->toThread()->bot())->toBeNull();
});
