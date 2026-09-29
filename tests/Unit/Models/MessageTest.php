<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $this->thread = new Thread('fake', 'C1', 'T1', directMessage: true, bot: 'demo');
});

function inboundMessage(Thread $thread, array $attachments = [], array $unavailable = [], ?string $eventId = null): Message
{
    return new Message(
        thread: $thread,
        text: 'Hello',
        user: new User('U1', 'Uma', 'uma'),
        sentAt: new DateTimeImmutable('2026-08-09T10:20:30.123456+00:00'),
        isMention: true,
        isDirectMessage: true,
        id: '10',
        eventId: $eventId,
        editedAt: new DateTimeImmutable('2026-08-09T10:21:30.654321+00:00'),
    )->withAttachments(collect($attachments), collect($unavailable));
}

function storedEvent(Message $message, string $bot = 'demo'): Message
{
    app(ConversationStore::class)->queueUserMessage($message->withThread($message->thread()->withBot($bot)));

    return MessageModel::query()->sole()->toEvent();
}

it('rebuilds the whole message api from its row', function (): void {
    Storage::fake('attachments');
    config()->set('converse.attachments.disk', 'attachments');
    Storage::disk('attachments')->put('converse/file.txt', 'staged bytes');

    $attachments = [
        Attachment::fromStorage('converse/file.txt', 'attachments', 'notes.txt'),
        Attachment::fromUrl('https://example.com/a.png', 'a.png', 'image/png'),
    ];
    $unavailable = [new Attachment(AttachmentType::Document, name: 'huge.zip', unavailable: 'too large')];

    $message = inboundMessage($this->thread, $attachments, $unavailable);

    expect(eventApi(storedEvent($message)))->toBe(eventApi($message->withStorageId(1)));
});

it('rebuilds a channel mention from its row', function (): void {
    $thread = new Thread('fake', 'C1', 'T1', bot: 'demo');

    $message = new Message($thread, '@demo deploy', new User('U1', 'Uma', 'uma'), new DateTimeImmutable('2026-08-09T10:20:30.123456+00:00'), isMention: true, id: '10');

    expect(eventApi(storedEvent($message)))->toBe(eventApi($message->withStorageId(1)));
});

it('rebuilds a scheduled message from its row', function (): void {
    $thread = new Thread('fake', 'C1', 'T1', bot: 'demo');

    $message = new Message($thread, 'Daily standup', new User('U1'), new DateTimeImmutable('2026-08-09T10:20:30.123456+00:00'), isScheduled: true);

    expect(eventApi(storedEvent($message)))->toBe(eventApi($message->withStorageId(1)));
});

it('rebuilds a message that was never edited from its row', function (): void {
    $message = new Message($this->thread, 'Hello', new User('U1'), new DateTimeImmutable('2026-08-09T10:20:30.123456+00:00'), isDirectMessage: true, id: '10');

    $restored = storedEvent($message);

    expect(eventApi($restored))->toBe(eventApi($message->withStorageId(1)))
        ->and($restored->isEdited())->toBeFalse();
});

it('rebuilds the microsecond timestamps the platform sent', function (): void {
    $restored = storedEvent(inboundMessage($this->thread));

    expect($restored->sentAt()->format('Y-m-d H:i:s.u'))->toBe('2026-08-09 10:20:30.123456')
        ->and($restored->editedAt()?->format('Y-m-d H:i:s.u'))->toBe('2026-08-09 10:21:30.654321');
});

it('reads staged attachment bytes back through the rebuilt message', function (): void {
    Storage::fake('attachments');
    config()->set('converse.attachments.disk', 'attachments');
    Storage::disk('attachments')->put('converse/file.txt', 'staged bytes');

    $staged = Attachment::fromStorage('converse/file.txt', 'attachments', 'notes.txt');
    $missing = new Attachment(AttachmentType::Document, name: 'huge.zip', unavailable: 'too large');

    $restored = storedEvent(inboundMessage($this->thread, [$staged], [$missing]));

    expect($restored->attachments())->toEqual(collect([$staged]))
        ->and($restored->unavailableAttachments())->toEqual(collect([$missing]))
        ->and($restored->attachments()[0]->contents())->toBe('staged bytes')
        ->and($restored->attachments()[0]->size())->toBe($staged->size());
});

it('drops only the turn context the platform owns', function (): void {
    $thread = new Thread('fake', 'C1', 'T1', new User('U1', 'Uma', 'uma'), true, 'demo', '10');

    $message = inboundMessage($thread, eventId: 'Ev123')
        ->withOthers(collect([new Message($thread, 'Earlier', new User('U2'), new DateTimeImmutable)]));

    $restored = storedEvent($message);

    expect($restored->eventId())->toBeNull()
        ->and($restored->others())->toBeEmpty()
        ->and($restored->batch()->count())->toBe(1)
        ->and($restored->thread()->user())->toBeNull()
        ->and($restored->storageId())->toBe(1);
});

it('rebuilds a message row without lazy loading its thread', function (): void {
    $message = inboundMessage($this->thread);

    app(ConversationStore::class)->queueUserMessage($message->withThread($message->thread()->withBot('demo')));

    Model::preventLazyLoading();

    try {
        expect(eventApi(MessageModel::query()->sole()->toEvent()))->toBe(eventApi($message->withStorageId(1)));
    } finally {
        Model::preventLazyLoading(false);
    }
});

it('fails when the row points at a thread that does not exist', function (): void {
    app(ConversationStore::class)->queueUserMessage(inboundMessage($this->thread));

    $row = MessageModel::query()->sole();
    $row->thread_id = ThreadModel::query()->max('id') + 1;

    expect(fn (): Message => $row->toEvent())->toThrow(ShouldNotHappenException::class);
});
