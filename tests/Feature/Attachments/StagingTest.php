<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Actions\StageInboundAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Drivers\Driver as BaseDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

function stagedMessage(Attachment ...$attachments): Message
{
    return Message::make(
        thread: new Thread('fake', 'C1', 'T1'),
        text: 'Here you go',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    )->withAttachments(collect($attachments));
}

function inbound(string $id, string $mimeType, ?int $size = null, ?string $name = null): Attachment
{
    return new Attachment(
        type: AttachmentType::fromMimeType($mimeType),
        mimeType: $mimeType,
        name: $name,
        size: $size,
        id: $id,
        url: 'https://files.example.com/'.$id,
    );
}

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');
    config()->set('converse.attachments.path', 'converse/attachments');
    config()->set('converse.attachments.mime_types', ['text/plain', 'image/png']);
    config()->set('converse.attachments.max_bytes', 64);
    config()->set('converse.attachments.max_files', 2);

    $this->fake = Converse::fake();
    $this->action = app(StageInboundAttachmentsAction::class);
});

it('stages an allowed attachment onto the configured disk', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');
    $message = stagedMessage(inbound('F1', 'text/plain', name: 'notes.txt'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toHaveCount(1);

    $attachment = $message->attachments()[0];

    expect($attachment->isStored())->toBeTrue()
        ->and($attachment->disk())->toBe('attachments')
        ->and($attachment->path())->toStartWith('converse/attachments/fake/'.substr(hash('sha256', new Thread('fake', 'C1', 'T1')->encode()), 0, 32).'/')
        ->and($attachment->path())->toEndWith('/file.txt')
        ->and($attachment->name())->toBe('notes.txt')
        ->and($attachment->mimeType())->toBe('text/plain')
        ->and($attachment->size())->toBe(11)
        ->and($attachment->url())->toBeNull()
        ->and($attachment->contents())->toBe('hello world');
});

it('reads a stored attachment from its disk rather than downloading it', function (): void {
    Storage::disk('attachments')->put('exports/notes.txt', 'hello world');

    $stored = new Attachment(
        type: AttachmentType::Document,
        mimeType: 'text/plain',
        name: 'notes.txt',
        id: 'F1',
        disk: 'attachments',
        path: 'exports/notes.txt',
    );

    $message = $this->action->handle($this->fake, stagedMessage($stored));

    expect($message->unavailableAttachments())->toBeEmpty()
        ->and($message->attachments()[0]->contents())->toBe('hello world');
});

it('never derives the stored path from the supplied filename', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello');
    $message = stagedMessage(inbound('F1', 'text/plain', name: '../../../../etc/passwd'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments()[0]->path())->not->toContain('..')
        ->and($message->attachments()[0]->path())->not->toContain('passwd')
        ->and($message->attachments()[0]->name())->toBe('passwd');
});

it('drops an attachment whose declared media type is not allowed', function (): void {
    $message = stagedMessage(inbound('F1', 'image/svg+xml'), inbound('F2', 'text/html'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($message->text())->toBe('Here you go');
});

it('keeps a dropped attachment visible to the agent with the reason it cannot be read', function (): void {
    $message = stagedMessage(inbound('F1', 'audio/ogg', name: 'voice.ogg'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($message->unavailableAttachments())->toHaveCount(1)
        ->and($message->unavailableAttachments()[0]->unavailable())->toBe('this bot cannot read audio files')
        ->and($message->unavailableAttachments()[0]->isStored())->toBeFalse()
        ->and($message->toContext())->toContain('unavailable="this bot cannot read audio files"');
});

it('reports an oversized attachment as too large', function (): void {
    $message = stagedMessage(inbound('F1', 'text/plain', size: 4096));

    $message = $this->action->handle($this->fake, $message);

    expect($message->unavailableAttachments()[0]->unavailable())->toBe('the file is too large');
});

it('hands back a refused attachment without the bytes it arrived with', function (): void {
    $message = stagedMessage(new Attachment(
        type: AttachmentType::Audio,
        mimeType: 'audio/ogg',
        name: 'voice.ogg',
        size: 5,
        id: 'F1',
        contents: 'voice',
    ));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($message->unavailableAttachments()->sole()->hasContents())->toBeFalse()
        ->and($message->unavailableAttachments()->sole()->name())->toBe('voice.ogg');
});

it('files a refused attachment that arrived already stored as unavailable', function (): void {
    Storage::disk('attachments')->put('elsewhere/voice.ogg', 'voice');

    $message = stagedMessage(new Attachment(
        type: AttachmentType::Audio,
        mimeType: 'audio/ogg',
        id: 'F1',
        disk: 'attachments',
        path: 'elsewhere/voice.ogg',
    ));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($message->unavailableAttachments()->sole()->isStored())->toBeFalse()
        ->and($message->unavailableAttachments()->sole()->unavailable())->toBe('this bot cannot read audio files');
});

it('drops an attachment whose bytes are not what the platform declared', function (): void {
    $this->fake->withAttachmentContents('F1', '<html><body>phishing</body></html>');
    $message = stagedMessage(inbound('F1', 'image/png', name: 'kitten.png'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and(Storage::disk('attachments')->allFiles())->toBeEmpty();
});

it('drops an attachment whose declared size exceeds the maximum', function (): void {
    $message = stagedMessage(inbound('F1', 'text/plain', size: 5_000_000));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty();
});

it('drops an attachment whose body exceeds the maximum even when the declared size lies', function (): void {
    $this->fake->withAttachmentContents('F1', str_repeat('a', 5_000));
    $message = stagedMessage(inbound('F1', 'text/plain', size: 3));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and(Storage::disk('attachments')->allFiles())->toBeEmpty();
});

it('keeps the turn going when one attachment of several fails', function (): void {
    $this->fake->withAttachmentContents('F1', 'first');
    $this->fake->withAttachmentContents('F3', 'third');

    $message = stagedMessage(
        inbound('F1', 'text/plain'),
        inbound('F2', 'application/x-msdownload'),
        inbound('F3', 'text/plain'),
    );

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toHaveCount(2)
        ->and($message->attachments()->map(fn (Attachment $attachment): string => $attachment->contents())->all())
        ->toBe(['first', 'third']);
});

it('stops staging at the per-message limit', function (): void {
    foreach (['F1', 'F2', 'F3'] as $id) {
        $this->fake->withAttachmentContents($id, $id);
    }

    $message = stagedMessage(inbound('F1', 'text/plain'), inbound('F2', 'text/plain'), inbound('F3', 'text/plain'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toHaveCount(2);
});

it('stops staging once the time budget is exhausted', function (): void {
    $this->fake->withAttachmentContents('F1', 'first');

    $message = stagedMessage(inbound('F1', 'text/plain'));

    $message = $this->action->handle($this->fake, $message, microtime(true) - 1);

    expect($message->attachments())->toBeEmpty();
});

it('reuses an already staged file instead of downloading it twice', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    $first = stagedMessage(inbound('F1', 'text/plain'));
    $first = $this->action->handle($this->fake, $first);

    $this->fake->withAttachmentContents('F1', 'DIFFERENT');

    $second = stagedMessage(inbound('F1', 'text/plain'));
    $second = $this->action->handle($this->fake, $second);

    expect($second->attachments()[0]->path())->toBe($first->attachments()[0]->path())
        ->and($second->attachments()[0]->contents())->toBe('hello world')
        ->and(Storage::disk('attachments')->allFiles())->toBe([$first->attachments()[0]->path(), dirname((string) $first->attachments()[0]->path()).'/mime']);
});

it('reuses the sniffed media type instead of the one the platform declared', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    $first = stagedMessage(inbound('F1', 'text/plain'));
    $first = $this->action->handle($this->fake, $first);

    $second = stagedMessage(inbound('F1', 'image/png'));
    $second = $this->action->handle($this->fake, $second);

    expect($second->attachments()[0]->mimeType())->toBe('text/plain')
        ->and($second->attachments()[0]->type())->toBe(AttachmentType::Document);
});

it('reports the attachments a driver cannot download as unavailable, staging those that carry their contents', function (): void {
    $driver = new class(['name' => 'plain']) extends BaseDriver
    {
        public function verify(Request $request): bool
        {
            return true;
        }

        public function events(array $payload): iterable
        {
            return [];
        }

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            return new SentMessage($thread, 'x');
        }
    };

    $carried = new Attachment(
        type: AttachmentType::Document,
        mimeType: 'text/plain',
        name: 'notes.txt',
        size: 11,
        id: 'F2',
        contents: 'hello world',
    );

    $message = stagedMessage(inbound('F1', 'text/plain'), $carried);

    $message = $this->action->handle($driver, $message);

    expect($driver)->not->toBeInstanceOf(SupportsDownloadAttachments::class)
        ->and($message->attachments())->toHaveCount(1)
        ->and($message->attachments()[0]->id())->toBe('F2')
        ->and($message->attachments()[0]->contents())->toBe('hello world')
        ->and($message->unavailableAttachments()->map(fn (Attachment $attachment): array => [$attachment->id(), $attachment->unavailable()])->all())
        ->toBe([['F1', 'this connection cannot download files']]);
});

it('stages an attachment that carries its contents without downloading it', function (): void {
    $message = stagedMessage(new Attachment(
        type: AttachmentType::Document,
        mimeType: 'text/plain',
        name: 'notes.txt',
        size: 11,
        id: 'F1',
        contents: 'hello world',
    ));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments()[0]->isStored())->toBeTrue()
        ->and($message->attachments()[0]->hasContents())->toBeFalse()
        ->and($message->attachments()[0]->contents())->toBe('hello world');
});

it('stays quiet about a file the sender got wrong', function (string $mimeType, ?int $size, string $contents, string $summary): void {
    Exceptions::fake();

    $this->fake->withAttachmentContents('F1', $contents);

    $message = stagedMessage(inbound('F1', $mimeType, size: $size));

    $message = $this->action->handle($this->fake, $message);

    expect($message->unavailableAttachments()[0]->unavailable())->toBe($summary);

    Exceptions::assertNothingReported();
})->with([
    'declared type' => ['image/svg+xml', null, 'hello', 'this bot cannot read image files'],
    'declared size' => ['text/plain', 4096, 'hello', 'the file is too large'],
    'downloaded size' => ['text/plain', null, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'the file is too large'],
]);

it('reports a failure that is not the sender fault', function (): void {
    Exceptions::fake();

    config()->set('filesystems.disks.exposed', ['driver' => 'local', 'root' => storage_path('exposed'), 'visibility' => 'public']);
    config()->set('converse.attachments.disk', 'exposed');

    $this->fake->withAttachmentContents('F1', 'hello world');

    $message = stagedMessage(inbound('F1', 'text/plain'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->unavailableAttachments()[0]->unavailable())->toBe('it could not be read');

    Exceptions::assertReported(AttachmentException::class);
});

it('leaves a message without attachments untouched', function (): void {
    $message = stagedMessage();

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($this->fake)->toBeInstanceOf(Driver::class);
});

it('refuses to stage onto a disk the web can reach', function (array $disk): void {
    config()->set('filesystems.disks.exposed', $disk);
    config()->set('converse.attachments.disk', 'exposed');

    $this->fake->withAttachmentContents('F1', 'hello world');
    $message = stagedMessage(inbound('F1', 'text/plain'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments())->toBeEmpty();
})->with([
    'declared public' => [['driver' => 'local', 'root' => '/tmp/exposed', 'visibility' => 'public']],
    'served over http' => [['driver' => 'local', 'root' => '/tmp/exposed', 'url' => 'https://example.com/storage']],
]);

it('reuses a staged video without mistaking it for another media type', function (): void {
    config()->set('converse.attachments.mime_types', ['video/mp4']);

    $this->fake->withAttachmentContents('F1', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom");

    $first = stagedMessage(inbound('F1', 'video/mp4'));
    $first = $this->action->handle($this->fake, $first);

    expect($first->attachments()[0]->path())->toEndWith('/file.mp4')
        ->and($first->attachments()[0]->mimeType())->toBe('video/mp4');

    $second = stagedMessage(inbound('F1', 'video/mp4'));
    $second = $this->action->handle($this->fake, $second);

    expect($second->attachments())->toHaveCount(1)
        ->and($second->attachments()[0]->mimeType())->toBe('video/mp4')
        ->and($second->attachments()[0]->path())->toBe($first->attachments()[0]->path());
});

it('re-checks a reused staged copy against the current allow-list', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    $first = stagedMessage(inbound('F1', 'image/png'));
    $first = $this->action->handle($this->fake, $first);

    expect($first->attachments()[0]->mimeType())->toBe('text/plain');

    config()->set('converse.attachments.mime_types', ['image/png']);

    $second = stagedMessage(inbound('F1', 'image/png'));
    $second = $this->action->handle($this->fake, $second);

    expect($second->attachments())->toBeEmpty()
        ->and($second->unavailableAttachments()[0]->unavailable())->toBe('this bot cannot read image files');
});

it('re-checks a reused staged copy against the current size limit', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    $first = stagedMessage(inbound('F1', 'text/plain'));
    $first = $this->action->handle($this->fake, $first);

    config()->set('converse.attachments.max_bytes', 4);

    $second = stagedMessage(inbound('F1', 'text/plain'));
    $second = $this->action->handle($this->fake, $second);

    expect($second->attachments())->toBeEmpty()
        ->and($second->unavailableAttachments()[0]->unavailable())->toBe('the file is too large');
});

it('never lets a single download outlast the staging budget', function (): void {
    config()->set('converse.attachments.timeout', 30);

    $driver = new class(['name' => 'slow']) extends BaseDriver implements SupportsDownloadAttachments
    {
        public int $timeout = 0;

        public function verify(Request $request): bool
        {
            return true;
        }

        public function events(array $payload): iterable
        {
            return [];
        }

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            return new SentMessage($thread, 'x');
        }

        public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
        {
            $this->timeout = $timeout;

            return 'hello';
        }
    };

    $this->action->handle($driver, stagedMessage(inbound('F1', 'text/plain')), microtime(true) + 5);

    expect($driver->timeout)->toBeLessThanOrEqual(5)->toBeGreaterThan(0);

    $this->action->handle($driver, stagedMessage(inbound('F2', 'text/plain')));

    expect($driver->timeout)->toBe(30);
});

it('reports a download the driver could not finish', function (): void {
    Exceptions::fake();

    $driver = new class(['name' => 'broken']) extends BaseDriver implements SupportsDownloadAttachments
    {
        public function verify(Request $request): bool
        {
            return true;
        }

        public function events(array $payload): iterable
        {
            return [];
        }

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            return new SentMessage($thread, 'x');
        }

        public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
        {
            throw new RuntimeException('the attachment host hung up');
        }
    };

    $message = stagedMessage(inbound('F1', 'text/plain'));

    $message = $this->action->handle($driver, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($message->unavailableAttachments()[0]->unavailable())->toBe('it could not be read');

    Exceptions::assertReported(RuntimeException::class);
});

it('stays quiet about a driver that hands back more bytes than the limit', function (): void {
    Exceptions::fake();

    $driver = new class(['name' => 'generous']) extends BaseDriver implements SupportsDownloadAttachments
    {
        public function verify(Request $request): bool
        {
            return true;
        }

        public function events(array $payload): iterable
        {
            return [];
        }

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            return new SentMessage($thread, 'x');
        }

        public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
        {
            return str_repeat('a', $maxBytes + 1);
        }
    };

    $message = stagedMessage(inbound('F1', 'text/plain'));

    $message = $this->action->handle($driver, $message);

    expect($message->attachments())->toBeEmpty()
        ->and($message->unavailableAttachments()[0]->unavailable())->toBe('the file is too large')
        ->and(Storage::disk('attachments')->allFiles())->toBeEmpty();

    Exceptions::assertNothingReported();
});

it('stages again when the staged copy lost its media type marker', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    $first = stagedMessage(inbound('F1', 'text/plain'));
    $first = $this->action->handle($this->fake, $first);

    Storage::disk('attachments')->put(dirname((string) $first->attachments()[0]->path()).'/mime', '');

    $this->fake->withAttachmentContents('F1', 'fresher bytes');

    $second = stagedMessage(inbound('F1', 'text/plain'));
    $second = $this->action->handle($this->fake, $second);

    expect($second->attachments())->toHaveCount(1)
        ->and($second->attachments()[0]->contents())->toBe('fresher bytes');
});

it('strips a windows separator the supplied filename hid a traversal behind', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello');
    $message = stagedMessage(inbound('F1', 'text/plain', name: '..\\..\\..\\etc\\passwd'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments()[0]->name())->toBe('passwd');
});

it('discards a supplied filename made only of dots', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello')->withAttachmentContents('F2', 'hello');
    $message = stagedMessage(inbound('F1', 'text/plain', name: '..'), inbound('F2', 'text/plain', name: '.'));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments()[0]->name())->toBeNull()
        ->and($message->attachments()[1]->name())->toBeNull();
});

it('keeps a supplied filename that is not valid utf-8', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello');
    $message = stagedMessage(inbound('F1', 'text/plain', name: "rapport-\xE9t\xE9.pdf"));

    $message = $this->action->handle($this->fake, $message);

    expect($message->attachments()[0]->name())->toBe("rapport-\xE9t\xE9.pdf");
});

it('caps a supplied filename by bytes rather than characters', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello');
    $message = stagedMessage(inbound('F1', 'text/plain', name: str_repeat('é', 300).'.txt'));

    $message = $this->action->handle($this->fake, $message);

    expect(strlen((string) $message->attachments()[0]->name()))->toBeLessThanOrEqual(255);
});
