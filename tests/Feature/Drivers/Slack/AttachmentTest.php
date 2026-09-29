<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');

    $this->driver = Converse::connection('slack');
});

function slackMessageWithFiles(array $files): array
{
    $payload = payload('slack/channel_message');
    $payload['event']['files'] = $files;

    return $payload;
}

it('normalizes shared files into attachments', function (): void {
    [$message] = iterator_to_array($this->driver->events(slackMessageWithFiles([[
        'id' => 'F123',
        'name' => 'quarter.pdf',
        'mimetype' => 'application/pdf',
        'size' => 2048,
        'url_private' => 'https://files.slack.com/files-pri/T1-F123/quarter.pdf',
    ]])));

    expect($message->attachments())->toHaveCount(1)
        ->and($message->attachments()[0]->type())->toBe(AttachmentType::Document)
        ->and($message->attachments()[0]->id())->toBe('F123')
        ->and($message->attachments()[0]->name())->toBe('quarter.pdf')
        ->and($message->attachments()[0]->mimeType())->toBe('application/pdf')
        ->and($message->attachments()[0]->size())->toBe(2048);
});

it('skips files that carry no downloadable URL', function (): void {
    [$message] = iterator_to_array($this->driver->events(slackMessageWithFiles([
        ['id' => 'F1', 'mimetype' => 'image/png'],
        ['id' => 'F2', 'mimetype' => 'image/png', 'mode' => 'tombstone', 'url_private' => 'https://files.slack.com/f2'],
    ])));

    expect($message->attachments())->toBeEmpty();
});

it('downloads a file with the bot token', function (): void {
    Http::fake(['files.slack.com/*' => Http::response('PNGDATA')]);

    $contents = $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Image, id: 'F1', url: 'https://files.slack.com/files-pri/T1-F1/a.png'),
        1024,
        10,
    );

    expect($contents)->toBe('PNGDATA');

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer xoxb-test'));
});

it('refuses to download from a host that is not Slack', function (string $url): void {
    Http::fake();

    $this->driver->downloadAttachment(new Attachment(AttachmentType::Image, id: 'F1', url: $url), 1024, 10);
})->with([
    'http://169.254.169.254/latest/meta-data/',
    'https://169.254.169.254/latest/meta-data/',
    'https://files.slack.com.evil.test/f',
    'http://files.slack.com/f',
])->throws(AttachmentException::class, 'untrusted host');

it('rejects the sign-in page Slack returns without the files:read scope', function (): void {
    Http::fake(['files.slack.com/*' => Http::response('<html><head><title>Sign in</title></head></html>', 200, ['Content-Type' => 'text/html; charset=utf-8'])]);

    $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Image, id: 'F1', url: 'https://files.slack.com/f'),
        1024,
        10,
    );
})->throws(AttachmentException::class, 'files:read');

it('aborts a download whose body exceeds the maximum', function (): void {
    Http::fake(['files.slack.com/*' => Http::response(str_repeat('a', 5000))]);

    $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Image, id: 'F1', url: 'https://files.slack.com/f'),
        16,
        10,
    );
})->throws(AttachmentTooLargeException::class, 'exceeds the configured maximum size');

it('aborts a download the server declares as too large before reading it', function (): void {
    Http::fake(['files.slack.com/*' => Http::response('a', 200, ['Content-Length' => '99999'])]);

    $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Image, id: 'F1', url: 'https://files.slack.com/f'),
        16,
        10,
    );
})->throws(AttachmentTooLargeException::class, 'exceeds the configured maximum size');

it('uploads a file through the external upload flow', function (): void {
    Http::fake([
        'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/abc', 'file_id' => 'F999']),
        'files.slack.com/upload/*' => Http::response('OK'),
        'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [[
            'id' => 'F999',
            'shares' => ['public' => ['C123' => [['ts' => '1700.5']]]],
        ]]]),
    ]);

    $sent = $this->driver->sendAttachment(
        new Thread('slack', 'C123', '1700.0'),
        Attachment::fromContents('report bytes', 'report.pdf', 'application/pdf'),
        'Latest numbers',
    );

    expect($sent->id())->toBe('1700.5');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'files.completeUploadExternal')
        && $request['channel_id'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['initial_comment'] === 'Latest numbers');
});

it('refuses an upload URL that is not on a Slack host', function (): void {
    Http::fake([
        'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => 'https://evil.test/upload', 'file_id' => 'F999']),
    ]);

    $this->driver->sendAttachment(new Thread('slack', 'C123'), Attachment::fromContents('x', 'a.txt', 'text/plain'));
})->throws(AttachmentException::class, 'untrusted attachment upload URL');

it('keeps a text file whose first bytes look like markup', function (): void {
    Http::fake(['files.slack.com/*' => Http::response('<html> is how you open a page', 200, ['Content-Type' => 'text/plain'])]);

    $contents = $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Document, id: 'F1', url: 'https://files.slack.com/f'),
        1024,
        10,
    );

    expect($contents)->toBe('<html> is how you open a page');
});

it('refuses the redirect Slack answers with when the token cannot read files', function (): void {
    Http::fake(['files.slack.com/*' => Http::response('', 302, ['Location' => 'https://slack.com/signin'])]);

    $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Image, id: 'F1', url: 'https://files.slack.com/f'),
        1024,
        10,
    );
})->throws(AttachmentException::class, 'status [302]');

it('leaves an id-less file without a shared staging reference', function (): void {
    [$message] = iterator_to_array($this->driver->events(slackMessageWithFiles([[
        'name' => 'a.png',
        'mimetype' => 'image/png',
        'url_private' => 'https://files.slack.com/files-pri/T1/a.png',
    ]])));

    expect($message->attachments()[0]->id())->toBeNull();
});

it('falls back to the file id when Slack shares no timestamp', function (): void {
    Http::fake([
        'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/abc', 'file_id' => 'F999']),
        'files.slack.com/upload/*' => Http::response('OK'),
        'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [['id' => 'F999']]]),
    ]);

    $sent = $this->driver->sendAttachment(
        new Thread('slack', 'C123'),
        Attachment::fromContents('report bytes', 'report.pdf', 'application/pdf'),
    );

    expect($sent->id())->toBe('F999');
});

it('shares an upload into a private channel', function (): void {
    Http::fake([
        'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/abc', 'file_id' => 'F999']),
        'files.slack.com/upload/*' => Http::response('OK'),
        'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [[
            'id' => 'F999',
            'shares' => ['private' => ['C123' => [['ts' => '1700.9']]]],
        ]]]),
    ]);

    $sent = $this->driver->sendAttachment(
        new Thread('slack', 'C123'),
        Attachment::fromContents('report bytes', 'report.pdf', 'application/pdf'),
    );

    expect($sent->id())->toBe('1700.9');
});

it('surfaces a connection failure while downloading a file', function (): void {
    Http::fake(fn (): never => throw new ConnectionException('cURL error 28: Operation timed out'));

    $this->driver->downloadAttachment(
        new Attachment(AttachmentType::Image, id: 'F1', url: 'https://files.slack.com/f'),
        1024,
        10,
    );
})->throws(ConnectionException::class, 'Operation timed out');
