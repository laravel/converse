<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Ai\AgentAttachments;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.attachments.disk', 'attachments');

    Storage::fake('attachments');
});

function attachmentTurn(string $text, string ...$names): Message
{
    return Message::make(
        thread: new Thread('telegram', 'C1', 'T1'),
        text: $text,
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    )->withAttachments(collect($names)->map(function (string $name): Attachment {
        Storage::disk('attachments')->put("converse/{$name}", 'bytes');

        return new Attachment(
            type: AttachmentType::Document,
            mimeType: 'application/pdf',
            name: $name,
            disk: 'attachments',
            path: "converse/{$name}",
        );
    }));
}

it('keeps the newest attachments when a turn exceeds the cap', function (): void {
    config()->set('converse.attachments.max_files', 2);

    $files = AgentAttachments::for(collect([
        attachmentTurn('oldest', 'a.pdf'),
        attachmentTurn('older', 'b.pdf'),
        attachmentTurn('driving', 'c.pdf'),
    ]));

    expect($files->map(fn (object $file): string => $file->name())->all())->toBe(['b.pdf', 'c.pdf']);
});
