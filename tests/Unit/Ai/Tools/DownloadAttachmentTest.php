<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\DownloadAttachment;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');

    Converse::fake();
    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');

    $this->thread = new Thread('fake', 'C1', 'T1');
});

function recordAttachment(Attachment $attachment, string $externalId = 'M1'): void
{
    $message = new Message(
        thread: new Thread('fake', 'C1', 'T1'),
        text: '',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
        id: $externalId,
        attachments: collect([$attachment]),
    );

    app(ConversationStore::class)->queueUserMessage($message->withThread($message->thread()->withBot('demo')));
}

function toolAttachment(string $path, string $mimeType, ?int $size = null, string $id = 'F1', string $name = 'notes.txt'): Attachment
{
    return new Attachment(
        type: AttachmentType::fromMimeType($mimeType),
        mimeType: $mimeType,
        name: $name,
        size: $size,
        id: $id,
        disk: 'attachments',
        path: $path,
    );
}

function readAttachment(string $id): array
{
    $thread = new Thread('fake', 'C1', 'T1', new User('U1'), false, 'demo');

    return app(ThreadContext::class)->for($thread, fn (): array => json_decode(
        new DownloadAttachment()->handle(new Request(['attachment_id' => $id])),
        true,
    ));
}

it('returns the text of a stored document', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/aa/file.txt', 'quarterly numbers');
    recordAttachment(toolAttachment('converse/attachments/fake/aa/file.txt', 'text/plain', 17));

    expect(readAttachment('F1'))->toBe([
        'attachment_id' => 'F1',
        'name' => 'notes.txt',
        'type' => 'document',
        'media_type' => 'text/plain',
        'size' => 17,
        'contents' => 'quarterly numbers',
        'unavailable' => null,
    ]);
});

it('describes an image without pretending it can read the pixels', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/bb/file.png', 'PNGBYTES');
    recordAttachment(toolAttachment('converse/attachments/fake/bb/file.png', 'image/png', 8, 'F2', 'shot.png'));

    $result = readAttachment('F2');

    expect($result['contents'])->toBeNull()
        ->and($result['type'])->toBe('image')
        ->and($result['name'])->toBe('shot.png')
        ->and($result['unavailable'])->toContain('cannot be inspected')
        ->and($result['unavailable'])->toContain('message addressed to you');
});

it('refuses a document that is not utf-8 text', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/cc/file.pdf', "%PDF-1.4\x80\xFF binary");
    recordAttachment(toolAttachment('converse/attachments/fake/cc/file.pdf', 'application/pdf', 22, 'F3', 'report.pdf'));

    expect(readAttachment('F3')['unavailable'])->toContain('not UTF-8 text');
});

it('refuses a document larger than the inline limit', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/dd/file.txt', 'x');
    recordAttachment(toolAttachment('converse/attachments/fake/dd/file.txt', 'text/plain', 900_000, 'F4'));

    expect(readAttachment('F4')['unavailable'])->toContain('larger than');
});

it('reports a staged copy that has since left the disk', function (): void {
    recordAttachment(toolAttachment('converse/attachments/fake/ee/file.txt', 'text/plain', 5, 'F5'));

    expect(readAttachment('F5')['unavailable'])->toContain('no longer on the disk');
});

it('never serves an attachment belonging to another thread', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/ff/file.txt', 'other thread');

    $message = new Message(
        thread: new Thread('fake', 'C9', 'T9'),
        text: '',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
        id: 'M9',
        attachments: collect([toolAttachment('converse/attachments/fake/ff/file.txt', 'text/plain', 12, 'F9')]),
    );

    app(ConversationStore::class)->queueUserMessage($message->withThread($message->thread()->withBot('demo')));

    $thread = new Thread('fake', 'C1', 'T1', new User('U1'), false, 'demo');

    $result = app(ThreadContext::class)->for($thread, fn (): string => new DownloadAttachment()->handle(new Request(['attachment_id' => 'F9'])));

    expect($result)->toContain('No stored attachment [F9]');
});

it('tells the model when the id is unknown', function (): void {
    $thread = $this->thread->withBot('demo')->withUser(new User('U1'));

    $result = app(ThreadContext::class)->for($thread, fn (): string => new DownloadAttachment()->handle(new Request(['attachment_id' => 'NOPE'])));

    expect($result)->toContain('No stored attachment [NOPE]')
        ->and($result)->toContain('ListMessages');
});

it('refuses a document whose bytes exceed the inline limit', function (): void {
    Storage::disk('attachments')->put('converse/attachments/fake/gg/file.txt', str_repeat('x', 300_000));
    recordAttachment(toolAttachment('converse/attachments/fake/gg/file.txt', 'text/plain', 12, 'F6'), 'M6');

    expect(readAttachment('F6')['unavailable'])->toContain('larger than');
});
