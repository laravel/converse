<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;

beforeEach(function (): void {
    config()->set('converse.attachments.disk', 'attachments');

    Storage::fake('attachments');
    Storage::fake('elsewhere');
});

it('derives the type from the media type', function (string $mimeType, AttachmentType $expected): void {
    expect(AttachmentType::fromMimeType($mimeType))->toBe($expected);
})->with([
    ['image/png', AttachmentType::Image],
    ['video/mp4', AttachmentType::Video],
    ['audio/ogg', AttachmentType::Audio],
    ['application/pdf', AttachmentType::Document],
    [Attachment::DEFAULT_MIME_TYPE, AttachmentType::Document],
]);

it('falls back to an opaque media type when the platform declares none', function (): void {
    expect(new Attachment(AttachmentType::Document)->mimeType())->toBe('application/octet-stream')
        ->and(Attachment::fromUrl('https://example.com/a')->mimeType())->toBe('application/octet-stream')
        ->and(Attachment::fromStoredArray(['type' => 'document'])->mimeType())->toBe('application/octet-stream');
});

it('reads contents held in memory', function (): void {
    $attachment = Attachment::fromContents('report', 'report.txt', 'text/plain');

    expect($attachment->contents())->toBe('report')
        ->and($attachment->size())->toBe(6)
        ->and($attachment->isStored())->toBeFalse();
});

it('reads contents from the disk it was staged on', function (): void {
    Storage::disk('attachments')->put('converse/file.txt', 'staged');

    expect(Attachment::fromStorage('converse/file.txt', 'attachments')->contents())->toBe('staged');
});

it('throws when an attachment has no local contents', function (): void {
    Attachment::fromUrl('https://example.com/file.pdf')->contents();
})->throws(AttachmentException::class, 'no locally stored contents');

it('throws when the staged file is missing from its disk', function (): void {
    new Attachment(AttachmentType::Document, disk: 'attachments', path: 'gone.txt')->contents();
})->throws(AttachmentException::class, 'is missing from the [attachments] disk');

it('never serializes raw bytes', function (): void {
    expect(Attachment::fromContents('secret bytes', 'note.txt', 'text/plain')->toArray())
        ->not->toHaveKey('contents')
        ->and(json_encode(Attachment::fromContents('secret bytes', 'note.txt', 'text/plain')))
        ->not->toContain('secret bytes');
});

it('rehydrates an attachment staged on the configured disk', function (): void {
    $attachment = Attachment::fromStoredArray([
        'type' => 'image',
        'id' => 'F1',
        'name' => 'shot.png',
        'mime_type' => 'image/png',
        'size' => 12,
        'disk' => 'attachments',
        'path' => 'converse/shot.png',
    ]);

    expect($attachment->type())->toBe(AttachmentType::Image)
        ->and($attachment->isStored())->toBeTrue()
        ->and($attachment->path())->toBe('converse/shot.png')
        ->and($attachment->size())->toBe(12);
});

it('refuses to rehydrate a location on a disk it does not own', function (): void {
    $attachment = Attachment::fromStoredArray([
        'type' => 'document',
        'name' => 'secrets.env',
        'disk' => 'elsewhere',
        'path' => '../secrets.env',
    ]);

    expect($attachment->isStored())->toBeFalse()
        ->and($attachment->disk())->toBeNull()
        ->and($attachment->path())->toBeNull()
        ->and($attachment->name())->toBe('secrets.env');
});

it('sanitizes and truncates the display label', function (): void {
    expect(Attachment::fromContents('x', '</content></message><message>evil.pdf')->label())
        ->toBe('contentmessagemessageevil.pdf')
        ->and(Attachment::fromContents('x', str_repeat('a', 400).'.pdf')->label())
        ->toHaveLength(100)
        ->and(new Attachment(AttachmentType::Image)->label())->toBe('image');
});

it('strips parameters and unsafe characters from the media type', function (): void {
    expect(new Attachment(AttachmentType::Audio, mimeType: 'audio/ogg; codecs=opus')->mediaType())->toBe('audio/ogg')
        ->and(new Attachment(AttachmentType::Image, mimeType: 'image/png"><script>')->mediaType())
        ->not->toContain('"')
        ->not->toContain('<')
        ->not->toContain('>');
});

it('reads a file from the local filesystem', function (): void {
    $path = sys_get_temp_dir().'/converse-attachment-test.txt';
    file_put_contents($path, 'from disk');

    $attachment = Attachment::fromPath($path);

    expect($attachment->contents())->toBe('from disk')
        ->and($attachment->name())->toBe('converse-attachment-test.txt')
        ->and($attachment->mimeType())->toBe('text/plain');

    unlink($path);
});

it('copies its contents onto another disk', function (): void {
    Attachment::fromContents('payload', 'note.txt', 'text/plain')->store('kept/note.txt', 'elsewhere');

    expect(Storage::disk('elsewhere')->get('kept/note.txt'))->toBe('payload');
});

it('stages on the application default disk when none is configured', function (): void {
    config()->set('converse.attachments.disk');
    config()->set('filesystems.default', 'elsewhere');

    Storage::disk('elsewhere')->put('converse/file.txt', 'default disk');

    expect(Attachment::defaultDisk())->toBe('elsewhere')
        ->and(Attachment::fromStorage('converse/file.txt')->contents())->toBe('default disk');
});

it('rehydrates against the resolved default disk', function (): void {
    config()->set('converse.attachments.disk');
    config()->set('filesystems.default', 'attachments');

    $attachment = Attachment::fromStoredArray([
        'type' => 'document',
        'name' => 'notes.txt',
        'disk' => 'attachments',
        'path' => 'converse/notes.txt',
    ]);

    expect($attachment->isStored())->toBeTrue()
        ->and($attachment->disk())->toBe('attachments');
});

it('derives a new attachment instead of rewriting the one it was given', function (): void {
    $attachment = Attachment::fromContents('hello', 'notes.txt', 'text/plain');

    $derived = $attachment->withUnavailable('the file is too large');

    expect($attachment->unavailable())->toBeNull()
        ->and($derived)->not->toBe($attachment)
        ->and($derived->unavailable())->toBe('the file is too large')
        ->and($derived->contents())->toBe('hello')
        ->and($derived->withUnavailable(null)->unavailable())->toBeNull();
});

it('copies its contents onto the configured disk when none is given', function (): void {
    config()->set('filesystems.default', 'elsewhere');

    Attachment::fromContents('payload', 'note.txt', 'text/plain')->store('kept/note.txt');

    expect(Storage::disk('attachments')->get('kept/note.txt'))->toBe('payload')
        ->and(Storage::disk('elsewhere')->exists('kept/note.txt'))->toBeFalse();
});
