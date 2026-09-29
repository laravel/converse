<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'secret-bot-token');
    config()->set('converse.connections.telegram.bot_username', 'demobot');

    $this->driver = Converse::connection('telegram');
});

function telegramMessageWith(array $media): array
{
    $payload = payload('telegram/message');
    $payload['message'] = [...$payload['message'], ...$media];

    return $payload;
}

it('normalizes each media kind into an attachment', function (array $media, AttachmentType $type, string $mimeType): void {
    [$message] = iterator_to_array($this->driver->events(telegramMessageWith($media)));

    expect($message->attachments())->toHaveCount(1)
        ->and($message->attachments()[0]->type())->toBe($type)
        ->and($message->attachments()[0]->mimeType())->toBe($mimeType);
})->with([
    'photo' => [['photo' => [['file_id' => 'SMALL', 'file_size' => 10], ['file_id' => 'LARGE', 'file_size' => 900]]], AttachmentType::Image, 'image/jpeg'],
    'document' => [['document' => ['file_id' => 'D1', 'file_name' => 'a.pdf', 'mime_type' => 'application/pdf']], AttachmentType::Document, 'application/pdf'],
    'voice' => [['voice' => ['file_id' => 'V1']], AttachmentType::Audio, 'audio/ogg'],
    'video' => [['video' => ['file_id' => 'M1', 'mime_type' => 'video/mp4']], AttachmentType::Video, 'video/mp4'],
    'sticker' => [['sticker' => ['file_id' => 'S1']], AttachmentType::Image, 'image/webp'],
]);

it('picks the largest photo size', function (): void {
    [$message] = iterator_to_array($this->driver->events(telegramMessageWith([
        'photo' => [['file_id' => 'SMALL', 'file_size' => 10], ['file_id' => 'LARGE', 'file_size' => 900]],
    ])));

    expect($message->attachments()[0]->id())->toBe('LARGE')
        ->and($message->attachments()[0]->size())->toBe(900);
});

it('downloads a file through the file endpoint', function (): void {
    Http::fake([
        'api.telegram.org/bot*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/file 1.jpg']]),
        'api.telegram.org/file/*' => Http::response('JPEGDATA'),
    ]);

    $contents = $this->driver->downloadAttachment(new Attachment(AttachmentType::Image, id: 'ABC'), 1024, 10);

    expect($contents)->toBe('JPEGDATA');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/file/bot')
        && str_contains($request->url(), 'photos/file%201.jpg'));
});

it('rejects a traversing file path', function (string $path): void {
    Http::fake(['api.telegram.org/bot*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => $path]])]);

    $this->driver->downloadAttachment(new Attachment(AttachmentType::Image, id: 'ABC'), 1024, 10);
})->with([
    '../../../../etc/passwd',
    '/etc/passwd',
    'photos/../../secrets.env',
    '',
])->throws(AttachmentException::class, 'unusable path');

it('never leaks the bot token when a download fails', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response('nope', 500)]);

    try {
        $this->driver->downloadAttachment(new Attachment(AttachmentType::Image, id: 'ABC'), 1024, 10);
    } catch (Throwable $throwable) {
        expect($throwable->getMessage())->toBe('Unable to download the Telegram attachment [ABC].')
            ->and($throwable->getMessage())->not->toContain('secret-bot-token');

        return;
    }

    $this->fail('The download should have failed.');
});

it('sends a stored file as multipart with a caption', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);

    $sent = $this->driver->sendAttachment(
        new Thread('telegram', '999'),
        Attachment::fromContents('%PDF-1.4', 'report.pdf', 'application/pdf'),
        'Latest numbers',
    );

    expect($sent->id())->toBe('42');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendDocument')
        && $request->isMultipart()
        && collect($request->data())->contains(fn (array $part): bool => $part['name'] === 'caption' && $part['contents'] === 'Latest numbers'));
});

it('hands a remote URL straight to telegram', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    $this->driver->sendAttachment(new Thread('telegram', '999'), Attachment::fromUrl('https://example.com/a.png', 'a.png', 'image/png'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendPhoto')
        && $request['photo'] === 'https://example.com/a.png');
});

it('surfaces a rejected upload without leaking the bot token', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: file is too big'], 400)]);

    try {
        $this->driver->sendAttachment(
            new Thread('telegram', '999'),
            Attachment::fromContents('%PDF-1.4', 'report.pdf', 'application/pdf'),
        );
    } catch (DriverRequestException $driverRequestException) {
        expect($driverRequestException->getMessage())->toContain('sendDocument')
            ->and($driverRequestException->getMessage())->toContain('file is too big')
            ->and($driverRequestException->getMessage())->not->toContain('secret-bot-token');

        return;
    }

    $this->fail('The upload should have been rejected.');
});

it('redacts the bot token from a failed upload connection', function (): void {
    Http::fake(fn (): never => throw new ConnectionException(
        'cURL error 28: Operation timed out for https://api.telegram.org/botsecret-bot-token/sendDocument',
    ));

    try {
        $this->driver->sendAttachment(
            new Thread('telegram', '999'),
            Attachment::fromContents('%PDF-1.4', 'report.pdf', 'application/pdf'),
        );
    } catch (ConnectionException $connectionException) {
        expect($connectionException->getMessage())->toContain('[redacted]')
            ->and($connectionException->getMessage())->not->toContain('secret-bot-token');

        return;
    }

    $this->fail('The upload should have failed.');
});
