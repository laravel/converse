<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');

    $this->fake = Converse::fake();
    $this->thread = new Thread('fake', 'C1', 'T1');
});

/**
 * @param  Collection<int, Attachment>  $attachments
 */
function fileMessage(?string $id = null, string $text = 'Send me the report', ?DateTimeImmutable $editedAt = null, Collection $attachments = new Collection): Message
{
    return new Message(
        thread: new Thread('fake', 'C1', 'T1'),
        text: $text,
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
        isDirectMessage: true,
        id: $id,
        editedAt: $editedAt,
        attachments: $attachments,
    );
}

it('sends a file through the thread and records it in the transcript', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        $message->thread()->sendAttachment(
            Attachment::fromContents('%PDF-1.4', 'report.pdf', 'application/pdf'),
            'Here it is',
        );
    };

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');
    Converse::incoming('demo', fileMessage());

    $this->fake->assertAttachmentSent('Here it is');

    $row = MessageModel::query()->where('role', 'bot')->sole();

    expect($row->text)->toBe('Here it is')
        ->and($row->attachments)->toHaveCount(1)
        ->and($row->attachments[0]->name())->toBe('report.pdf')
        ->and($row->attachments[0]->mimeType())->toBe('application/pdf')
        ->and($row->attachments[0]->hasContents())->toBeFalse();
});

it('falls back to the file name when no caption is given', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        $message->thread()->sendAttachment(Attachment::fromContents('x', 'notes.txt', 'text/plain'));
    };

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');
    Converse::incoming('demo', fileMessage());

    $this->fake->assertAttachmentSent('notes.txt');

    expect($this->fake->attachments())->toHaveCount(1)
        ->and($this->fake->attachments()[0]['attachment']->name())->toBe('notes.txt')
        ->and($this->fake->attachments()[0]['thread']->encode())->toBe($this->thread->encode());
});

it('reports the file message capability', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        expect($message->thread()->supports(Capability::SendAttachment))->toBeTrue()
            ->and($message->thread()->supports(Capability::DownloadAttachment))->toBeTrue();
    };

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');
    Converse::incoming('demo', fileMessage());
});

it('round-trips a staged attachment through the transcript', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/abc/file.txt', 'staged bytes');

    $store = app(ConversationStore::class);
    $message = fileMessage(id: 'M1', attachments: collect([new Attachment(
        type: AttachmentType::Document,
        mimeType: 'text/plain',
        name: 'notes.txt',
        size: 12,
        id: 'F1',
        disk: 'attachments',
        path: 'converse/attachments/fake/abc/file.txt',
    )]));

    $store->queueUserMessage($message->withThread($message->thread()->withBot('demo')));

    $restored = $store->messages($this->thread->withBot('demo'))->first();

    expect($restored->attachments())->toHaveCount(1)
        ->and($restored->attachments()[0]->id())->toBe('F1')
        ->and($restored->attachments()[0]->name())->toBe('notes.txt')
        ->and($restored->attachments()[0]->isStored())->toBeTrue()
        ->and($restored->attachments()[0]->contents())->toBe('staged bytes');
});

it('drops a staged location that no longer matches the configured disk', function (): void {
    $store = app(ConversationStore::class);
    $message = fileMessage(id: 'M2', attachments: collect([new Attachment(
        type: AttachmentType::Document,
        name: 'notes.txt',
        disk: 'attachments',
        path: 'converse/attachments/fake/abc/file.txt',
    )]));

    $store->queueUserMessage($message->withThread($message->thread()->withBot('demo')));

    config()->set('converse.attachments.disk', 'somewhere-else');

    $restored = $store->messages($this->thread->withBot('demo'))->first();

    expect($restored->attachments()[0]->isStored())->toBeFalse()
        ->and($restored->attachments()[0]->name())->toBe('notes.txt');
});

it('keeps attachments in step when a message is edited', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/abc/file.txt', 'staged bytes');

    $store = app(ConversationStore::class);
    $message = fileMessage(id: 'M3');

    $store->queueUserMessage($message->withThread($message->thread()->withBot('demo')));

    $edited = fileMessage(
        id: 'M3',
        text: 'Send me the report please',
        editedAt: new DateTimeImmutable,
        attachments: collect([new Attachment(
            type: AttachmentType::Document,
            mimeType: 'text/plain',
            name: 'added.txt',
            id: 'F9',
            disk: 'attachments',
            path: 'converse/attachments/fake/abc/file.txt',
        )]),
    );

    $store->storeUserMessage(new MessageUpdated($edited->withThread($edited->thread()->withBot('demo'))));

    $restored = $store->messages($this->thread->withBot('demo'))->first();

    expect($restored->text())->toBe('Send me the report please')
        ->and($restored->attachments())->toHaveCount(1)
        ->and($restored->attachments()[0]->name())->toBe('added.txt')
        ->and($restored->attachments()[0]->contents())->toBe('staged bytes');
});
