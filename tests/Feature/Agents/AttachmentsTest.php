<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');
    config()->set('converse.attachments.max_files', 5);

    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];
    MemoryAgent::$attachments = [];

    $this->converse = Converse::fake();

    Converse::agent('support', MemoryAgent::class)->connection('telegram');
});

function staged(AttachmentType $type, string $path, string $name, string $mimeType): Attachment
{
    Storage::disk('attachments')->put($path, 'bytes');

    return new Attachment(
        type: $type,
        mimeType: $mimeType,
        name: $name,
        size: 5,
        id: 'F-'.$name,
        disk: 'attachments',
        path: $path,
    );
}

function agentMessage(string $text, Attachment ...$attachments): Message
{
    return Message::make(
        thread: new Thread('telegram', 'C1', 'T1'),
        text: $text,
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    )->withDirectMessage()->withAttachments(collect($attachments));
}

it('hands staged attachments to the agent as stored files', function (): void {
    Converse::incoming('support', agentMessage(
        'Read this',
        staged(AttachmentType::Document, 'converse/a.pdf', 'quarter.pdf', 'application/pdf'),
        staged(AttachmentType::Image, 'converse/b.png', 'chart.png', 'image/png'),
    ));

    [$attachments] = MemoryAgent::$attachments;

    expect($attachments)->toHaveCount(2)
        ->and($attachments[0])->toBeInstanceOf(Document::class)
        ->and($attachments[1])->toBeInstanceOf(Image::class)
        ->and($attachments[0]->name())->toBe('quarter.pdf')
        ->and($attachments[0]->mimeType())->toBe('application/pdf')
        ->and($attachments[0]->content())->toBe('bytes');
});

it('serializes attachments as compact references rather than inline bytes', function (): void {
    Converse::incoming('support', agentMessage('Read this', staged(
        AttachmentType::Document,
        'converse/a.pdf',
        'quarter.pdf',
        'application/pdf',
    )));

    [$attachments] = MemoryAgent::$attachments;
    $encoded = json_encode(array_map(fn (File $file): array => $file->toArray(), $attachments));

    expect($encoded)->toContain('stored-document')
        ->toContain('converse\\/a.pdf')
        ->toContain('"disk":"attachments"')
        ->not->toContain('base64')
        ->not->toContain('bytes');
});

it('describes attachments in the prompt without revealing where they are stored', function (): void {
    Converse::incoming('support', agentMessage('Read this', staged(
        AttachmentType::Document,
        'converse/a.pdf',
        'quarter.pdf',
        'application/pdf',
    )));

    expect(MemoryAgent::$prompts[0])
        ->toContain('<attachment attachment_id="F-quarter.pdf" name="quarter.pdf" type="document" media_type="application/pdf" />')
        ->not->toContain('converse/a.pdf')
        ->not->toContain('"attachments"');
});

it('sends no attachments when the message carries none', function (): void {
    Converse::incoming('support', agentMessage('Just text'));

    expect(MemoryAgent::$attachments[0])->toBeEmpty();
});

it('never forwards an attachment that was not staged', function (): void {
    Converse::incoming('support', agentMessage(
        'Read this',
        new Attachment(AttachmentType::Document, name: 'unstaged.pdf', id: 'F1', url: 'https://example.com/a.pdf'),
    ));

    expect(MemoryAgent::$attachments[0])->toBeEmpty();
});

it('caps how many attachments reach a single turn', function (): void {
    config()->set('converse.attachments.max_files', 2);

    Converse::incoming('support', agentMessage(
        'Read these',
        staged(AttachmentType::Document, 'converse/a.pdf', 'a.pdf', 'application/pdf'),
        staged(AttachmentType::Document, 'converse/b.pdf', 'b.pdf', 'application/pdf'),
        staged(AttachmentType::Document, 'converse/c.pdf', 'c.pdf', 'application/pdf'),
    ));

    expect(MemoryAgent::$attachments[0])->toHaveCount(2);
});
