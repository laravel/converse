<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Files\StoredImage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Converse\Attachment;
use Laravel\Converse\Attachments\StagingDirectory;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Run;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\BasicConversationStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

/**
 * @param  list<array<string, mixed>>  $parts
 */
function postWebFiles(array $parts, string $bot = 'helper', string $messageId = 'm1'): TestResponse
{
    return test()->postJson("/converse/{$bot}/web", webTurnPayload($parts, $messageId));
}

/**
 * @param  array<int, mixed>  $files
 */
function postWebUploads(array $files, string $text = 'Look', string $bot = 'helper', string $messageId = 'm1'): TestResponse
{
    return test()->post("/converse/{$bot}/web", webTurnPayload($text, $messageId, extra: ['files' => $files]), ['Accept' => 'application/json']);
}

function fileLink(string $bot): string
{
    return collect(Converse::chat($bot)->toArray()['messages'][0]['content'])->firstWhere('source.type', 'url')['source']['value'];
}

/**
 * @return array<string, mixed>
 */
function filePart(string $bot, string $type): array
{
    return collect(Converse::chat($bot)->toArray()['messages'][0]['content'])->firstWhere('type', $type);
}

/**
 * @return array<string, array{Closure(string, string): TestResponse}>
 */
function sendingFiles(): array
{
    return [
        'a sent file part' => [fn (string $text, string $bot): TestResponse => postWebFiles(array_values(array_filter([
            [...webImagePart(), 'metadata' => ['filename' => 'receipt.png']],
            $text === '' ? null : ['type' => 'text', 'text' => $text],
        ])), $bot)],
        'an upload' => [fn (string $text, string $bot): TestResponse => postWebUploads([pngUpload()], $text, $bot)],
    ];
}

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');

    $this->received = null;

    DirectMessageHandler::$callback = function (Message $message): SentMessage {
        $this->received = $message;

        return $message->thread()->send('Got it.');
    };

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('hands a handler bot the files sent with a web message, staged on the attachment disk', function (Closure $send): void {
    $send('Look', 'helper')->assertAccepted();

    $attachment = $this->received->attachments()->sole();

    expect($this->received->text())->toBe('Look')
        ->and($attachment->name())->toBe('receipt.png')
        ->and($attachment->mimeType())->toBe('image/png')
        ->and($attachment->isStored())->toBeTrue()
        ->and($attachment->disk())->toBe('attachments')
        ->and($attachment->contents())->toBe(pngBytes());
})->with(sendingFiles());

it('hands a handler bot a message of files alone', function (Closure $send): void {
    $send('', 'helper')->assertAccepted();

    expect($this->received->text())->toBe('')
        ->and($this->received->attachments())->toHaveCount(1);
})->with(sendingFiles());

it('stages no files for a turn sent to a busy thread', function (Closure $send): void {
    app(RunStore::class)->claim(webThread(bot: 'helper'), 'live-run', 30);

    $send('Look', 'helper')
        ->assertStatus(409)
        ->assertJson(['message' => 'This chat thread is already answering.']);

    expect(Storage::disk('attachments')->allFiles())->toBeEmpty()
        ->and($this->received)->toBeNull();
})->with(sendingFiles());

it('stages no files for a turn over the rate limit', function (Closure $send): void {
    RateLimiter::for('converse-send', fn (): Limit => Limit::perMinute(1)->by('owner'));

    postWebTurn('First', 'helper', 'm0', 'thread-0')->assertAccepted();

    $send('Look', 'helper')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'rate_limited');

    expect(Storage::disk('attachments')->allFiles())->toBeEmpty();
})->with(sendingFiles());

it('stages no files for a turn over the running turns cap', function (Closure $send): void {
    Queue::fake();
    config()->set('converse.connections.web.concurrent_turns', 1);

    postWebTurn('First', 'helper', 'm0', 'thread-0')->assertAccepted();

    $send('Look', 'helper')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'concurrent_turn_limit');

    expect(Storage::disk('attachments')->allFiles())->toBeEmpty();
})->with(sendingFiles());

it('stages no files for a message sent again after it was answered', function (Closure $send): void {
    $send('Look', 'helper')->assertAccepted();

    Storage::fake('attachments');

    $send('Look', 'helper')
        ->assertStatus(409)
        ->assertJson(['message' => 'This message was already sent.']);

    expect(Storage::disk('attachments')->allFiles())->toBeEmpty();
})->with(sendingFiles());

it('prompts a web agent with the staged copies of its files rather than their bytes', function (Closure $send): void {
    Queue::fake();

    PersistentMemoryAgent::fake(['Nice receipt.']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $send('Look', 'support')->assertAccepted();

    expect(serialize(Queue::pushed(RunWebTurn::class)->sole()))->not->toContain(pngBytes())
        ->and(serialize(Queue::pushed(RunWebTurn::class)->sole()))->not->toContain(base64_encode(pngBytes()))
        ->and(Storage::disk('attachments')->allFiles())->not->toBeEmpty();

    workQueuedWebTurns();

    PersistentMemoryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Look'
        && $prompt->attachments->sole() instanceof StoredImage
        && $prompt->attachments->sole()->content() === pngBytes());

    expect(DB::table('agent_conversation_messages')->where('role', 'user')->value('attachments'))
        ->toContain('stored-image')
        ->not->toContain(base64_encode(pngBytes()));
})->with(sendingFiles());

it('reads a sent file part the way laravel/ai does', function (): void {
    postWebFiles([
        ['type' => 'document', 'source' => ['type' => 'data', 'value' => base64_encode(pngBytes()), 'mimeType' => 'IMAGE/PNG'], 'metadata' => ['filename' => ['not', 'a', 'name']]],
        ['type' => 'text', 'text' => 'Look'],
    ])->assertAccepted();

    $attachment = $this->received->attachments()->sole();

    expect($attachment->mimeType())->toBe('image/png')
        ->and($attachment->name())->toBeNull()
        ->and($attachment->contents())->toBe(pngBytes());
});

it("stores the files with the handler thread's message", function (): void {
    postWebFiles([webImagePart(), ['type' => 'text', 'text' => 'Look']])->assertAccepted();

    $stored = MessageModel::query()->where('role', 'user')->sole();

    expect($stored->attachments->map(fn (Attachment $attachment): string => $attachment->mimeType())->all())->toBe(['image/png']);
});

it('renders the files of a handler message on reload as signed links', function (): void {
    postWebUploads([pngUpload()])->assertAccepted();

    $content = Converse::chat('helper')->toArray()['messages'][0]['content'];

    expect($content[0])->toBe(['type' => 'text', 'text' => 'Look'])
        ->and($content[1])->toMatchArray([
            'type' => 'image',
            'metadata' => ['filename' => 'receipt.png'],
        ])
        ->and($content[1]['source'])->toMatchArray(['type' => 'url', 'mimeType' => 'image/png'])
        ->and($content[1]['source']['value'])->toMatch('#^/converse/helper/web/thread-1/files/[0-9a-f]{32}/file\.png\?#')
        ->and($content[1]['source']['value'])->not->toContain('converse/attachments');

    $response = $this->get($content[1]['source']['value'])->assertOk();

    expect($response->streamedContent())->toBe(pngBytes())
        ->and($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; style-src 'unsafe-inline'; sandbox");
});

it('returns not found for a link to a file that is gone', function (): void {
    postWebUploads([pngUpload()])->assertAccepted();

    $url = fileLink('helper');

    Storage::disk('attachments')->deleteDirectory('converse');

    $this->get($url)->assertNotFound();
});

it('downloads a file that is not media rather than showing it', function (): void {
    config()->set('converse.attachments.mime_types', ['image/png', 'text/plain']);

    postWebUploads([pngUpload('notes.txt', 'Just some text.')])->assertAccepted();

    $response = $this->get(fileLink('helper'))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toBe('attachment; filename=notes.txt')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; style-src 'unsafe-inline'; sandbox");
});

it('hides a file behind a link with a tampered signature', function (): void {
    postWebUploads([pngUpload()])->assertAccepted();

    $this->get(str_replace('signature=', 'signature=0', fileLink('helper')))->assertNotFound();
});

it('hides a file behind a link once it expires', function (): void {
    config()->set('converse.attachments.url_ttl', 300);

    postWebUploads([pngUpload()])->assertAccepted();

    $url = fileLink('helper');

    $this->travel(6)->minutes();

    $this->get($url)->assertNotFound();
});

it("hides a file from anyone but the thread's owner, link or not", function (): void {
    postWebUploads([pngUpload()])->assertAccepted();

    $url = fileLink('helper');

    $this->actingAs(new GenericUser(['id' => 8]))->get($url)->assertNotFound();
});

it("signs no link to a file outside the thread's own files", function (string $path): void {
    $driver = app(BotRegistrar::class)->webConnection('helper', 'web');

    expect($driver->fileUrl(webThread(bot: 'helper'), $path))->toBeNull();
})->with([
    'another directory' => ['secrets.txt'],
    'another thread' => ['converse/attachments/web/'.str_repeat('0', 32).'/'.str_repeat('a', 32).'/file.png'],
    'a traversal out of the thread' => [fn (): string => StagingDirectory::forThread(webThread(bot: 'helper')).'/'.str_repeat('a', 32).'/../../../../secrets.txt'],
]);

it("serves nothing outside the thread's own files, however the path is spelled", function (string $path): void {
    postWebUploads([pngUpload()])->assertAccepted();

    Storage::disk('attachments')->put('secrets.txt', 'secret');

    $this->get('/converse/helper/web/thread-1/files/'.$path)->assertNotFound();
})->with([
    'a traversal' => ['../../../../secrets.txt'],
    'an encoded traversal' => ['%2e%2e%2F%2e%2e%2Fsecrets.txt'],
    'a backslash' => [str_repeat('a', 32).'%5Cfile.png'],
    'an absolute path' => ['%2Fsecrets.txt'],
]);

it('serves the file the signed link names, whatever path the query adds', function (): void {
    postWebUploads([pngUpload()])->assertAccepted();

    Storage::disk('attachments')->put('secrets.txt', 'secret');

    $this->get(fileLink('helper').'&path=secrets.txt')->assertNotFound();

    expect($this->get(fileLink('helper'))->assertOk()->streamedContent())->toBe(pngBytes());
});

it('keeps the bytes of a file that could not be staged out of the queued turn', function (): void {
    Queue::fake();

    config()->set('filesystems.disks.attachments.visibility', 'public');

    postWebUploads([pngUpload()])->assertAccepted();

    expect(serialize(Queue::pushed(RunWebTurn::class)->sole()))->not->toContain(pngBytes())
        ->and(Storage::disk('attachments')->allFiles())->toBeEmpty();
});

it('shortens a long upload name the way other platforms do', function (): void {
    postWebUploads([pngUpload(str_repeat('a', 300).'.png')])->assertAccepted();

    expect((string) $this->received->attachments()->sole()->name())->toHaveLength(255);
});

it('queues a handler turn with the staged files rather than their bytes', function (): void {
    Queue::fake();

    postWebFiles([webImagePart()])->assertAccepted();

    expect(serialize(Queue::pushed(RunWebTurn::class)->sole()))->not->toContain(pngBytes())
        ->and(Storage::disk('attachments')->allFiles())->not->toBeEmpty();
});

it('stores a message of files alone that bot middleware answered for a web agent', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to send files.');

            return null;
        });

    postWebFiles([webImagePart()], 'support')->assertAccepted();

    expect(MessageModel::query()->where('role', 'user')->sole()->attachments)->toHaveCount(1);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('never hands a bot a file another bot was sent under the same ids', function (): void {
    Converse::bot('other', DirectMessageHandler::class)->connection('web');

    postWebUploads([pngUpload()])->assertAccepted();
    postWebUploads([pngUpload(contents: pngBytes().'second')], 'Look', 'other')->assertAccepted();

    expect($this->received->attachments()->sole()->contents())->toBe(pngBytes().'second');
});

it('stores a new prompt for other files sent with the same text as an unanswered one', function (): void {
    Exceptions::fake();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(fn (): never => throw new RuntimeException('The provider fell over.'));

    postWebUploads([pngUpload()], 'Look', 'support')->assertAccepted();
    postWebUploads([pngUpload(contents: pngBytes().'second')], 'Look', 'support', 'm2')->assertAccepted();

    $prompts = DB::table('agent_conversation_messages')->where('role', 'user')->orderBy('created_at')->pluck('attachments');

    expect($prompts)->toHaveCount(2)
        ->and($prompts[0])->not->toBe($prompts[1]);
});

it('keeps one prompt for a retry that sends the same files again', function (): void {
    Exceptions::fake();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(fn (): never => throw new RuntimeException('The provider fell over.'));

    postWebUploads([pngUpload()], 'Look', 'support')->assertAccepted();
    postWebUploads([pngUpload()], 'Look', 'support', 'm2')->assertAccepted();

    expect(DB::table('agent_conversation_messages')->where('role', 'user')->count())->toBe(1);
});

it('renders the files a web agent was prompted with on reload', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(['Nice receipt.']);

    postWebUploads([pngUpload()], 'Look', 'support')->assertAccepted();

    $file = filePart('support', 'image');

    expect($file['source'])->toMatchArray(['type' => 'url', 'mimeType' => 'image/png'])
        ->and($file['metadata'])->toBe(['filename' => 'receipt.png'])
        ->and($this->get($file['source']['value'])->assertOk()->streamedContent())->toBe(pngBytes());
});

it('renders a file a web agent was prompted with under the name it was sent with', function (Closure $send, string $name): void {
    config()->set('converse.attachments.mime_types', ['image/png', 'text/plain']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(['Noted.']);

    $send()->assertAccepted();

    $file = filePart('support', 'document');

    expect($file['metadata'])->toBe(['filename' => $name])
        ->and($this->get($file['source']['value'])->assertOk()->headers->get('Content-Disposition'))->toContain($name);
})->with([
    'punctuation' => [fn (): TestResponse => postWebUploads([pngUpload('notes,1.txt', 'Just some text.')], 'Look', 'support'), 'notes,1.txt'],
    'no name' => [fn (): TestResponse => postWebFiles([['type' => 'document', 'source' => ['type' => 'data', 'value' => base64_encode('Just some text.'), 'mimeType' => 'text/plain']]], 'support'), 'file.txt'],
]);

it('renders stored audio and video on reload, skipping files it cannot link to', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(['Got them.']);

    postWebUploads([pngUpload()], 'Listen', 'support')->assertAccepted();

    $directory = StagingDirectory::forThread(webThread());

    DB::table('agent_conversation_messages')->where('role', 'user')->update(['attachments' => json_encode([
        ['type' => 'stored-audio', 'path' => $directory.'/'.str_repeat('a', 32).'/file.ogg', 'disk' => 'attachments', 'name' => 'voice.ogg'],
        ['type' => 'stored-video', 'path' => $directory.'/'.str_repeat('b', 32).'/file.mp4', 'disk' => 'attachments', 'name' => 'clip.mp4'],
        ['type' => 'stored-image', 'path' => 'elsewhere/photo.png', 'disk' => 'attachments', 'name' => 'photo.png'],
        ['type' => 'stored-image', 'path' => $directory.'/'.str_repeat('c', 32).'/file.png', 'name' => 'diskless.png'],
        ['type' => 'remote-image', 'url' => 'https://example.com/receipt.png'],
        ['type' => 'stored-document', 'name' => 'notes.pdf'],
    ])]);

    $content = collect(Converse::chat('support')->toArray()['messages'][0]['content']);

    expect($content->pluck('type')->all())->toBe(['text', 'audio', 'video'])
        ->and($content->pluck('source.mimeType')->filter()->values()->all())->toBe(['audio/ogg', 'video/mp4']);
});

it('hands a reloaded agent thread both its file links and the approval it is paused on', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(['Checking.']);

    postWebUploads([pngUpload()], 'Delete it', 'support')->assertAccepted();

    storePausedToolCall(PersistentMemoryAgent::class, now()->addSecond());

    $chat = Converse::chat('support')->toArray();
    $prompt = collect($chat['messages'])->firstWhere('role', 'user');

    expect($chat['interrupts'][0])->toMatchArray(['id' => 'tool-1', 'toolCallId' => 'tool-1'])
        ->and($prompt['content'][0])->toBe(['type' => 'text', 'text' => 'Delete it'])
        ->and($prompt['content'][1]['source']['type'])->toBe('url')
        ->and(json_encode($chat))->not->toContain(base64_encode(pngBytes()));
});

it('renders the files of a conversation store that cannot paginate as signed links too', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    PersistentMemoryAgent::fake(['Nice receipt.']);

    postWebUploads([pngUpload()], 'Look', 'support')->assertAccepted();

    app()->instance(AiConversationStore::class, new BasicConversationStore(app(AiConversationStore::class)));

    $content = Converse::chat('support')->toArray()['messages'][0]['content'];
    $file = collect($content)->firstWhere('type', 'image');

    expect(json_encode($content))->not->toContain(base64_encode(pngBytes()))
        ->and($content[0])->toBe(['type' => 'text', 'text' => 'Look'])
        ->and($file['source'])->toMatchArray(['type' => 'url', 'mimeType' => 'image/png'])
        ->and($this->get($file['source']['value'])->assertOk()->streamedContent())->toBe(pngBytes());
});

it('rejects uploads outside the upload policy under the file they name', function (array $files, string $error, string $message): void {
    config()->set('converse.attachments.max_bytes', 100);
    config()->set('converse.attachments.max_files', 2);

    postWebUploads($files)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$error => $message]);

    expect($this->received)->toBeNull();
})->with([
    'too large' => [fn (): array => [pngUpload(contents: pngBytes().str_repeat("\0", 100))], 'files.0', 'The attachment may not be larger than 100 B.'],
    'contents of a disallowed type' => [fn (): array => [pngUpload(), pngUpload('kitten.png', "\x7fELF\x02\x01\x01\0")], 'files.1', 'The attachment type is not allowed.'],
    'not a file' => [fn (): array => ['receipt.png'], 'files.0', 'The files.0 field must be a file.'],
]);

it('refuses a file sent anywhere but the files field', function (array $payload, string $error): void {
    $this->post('/converse/helper/web', ['threadId' => 'thread-1', ...$payload], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$error => 'The attachments must be sent in the files field.']);

    expect(Run::query()->count())->toBe(0)
        ->and($this->received)->toBeNull();
})->with([
    'as the message' => [fn (): array => ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => pngUpload()]]], 'messages.0.content'],
    'in a part' => [fn (): array => ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => [['type' => 'text', 'text' => 'Look', 'metadata' => ['note' => pngUpload()]]]]]], 'messages.0.content.0.metadata.note'],
    'in a resume' => [fn (): array => ['resume' => [['interruptId' => 'call-1', 'payload' => pngUpload()]]], 'resume.0.payload'],
]);

it('accepts history whose earlier messages carry stored file links and parts the policy would refuse', function (): void {
    $this->postJson('/converse/helper/web', webTurnPayload(extra: ['messages' => [
        ['id' => 'm0', 'role' => 'user', 'content' => [
            ['type' => 'image', 'source' => ['type' => 'url', 'value' => '/converse/helper/web/thread-1/files?signature=abc', 'mimeType' => 'image/png']],
            ['type' => 'image', 'source' => ['type' => 'data', 'value' => 'not base64!', 'mimeType' => 'image/png']],
            ['type' => 'text', 'text' => 'Earlier'],
        ]],
        ['id' => 'a0', 'role' => 'assistant', 'content' => 'Earlier answer'],
        ['id' => 'm1', 'role' => 'user', 'content' => 'Look'],
    ]]))->assertAccepted();

    expect($this->received->id())->toBe('m1')
        ->and($this->received->text())->toBe('Look')
        ->and($this->received->attachments())->toBeEmpty();
});

it('still refuses a file link in the newest message, under its own index', function (): void {
    $this->postJson('/converse/helper/web', webTurnPayload(extra: ['messages' => [
        ['id' => 'm0', 'role' => 'user', 'content' => 'Earlier'],
        ['id' => 'm1', 'role' => 'user', 'content' => [
            ['type' => 'image', 'source' => ['type' => 'url', 'value' => 'https://example.com/receipt.png', 'mimeType' => 'image/png']],
        ]],
    ]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('messages.1.content.0.source.type');

    expect($this->received)->toBeNull();
});

it('names the size limit for a file in a newest message after history', function (): void {
    config()->set('converse.attachments.max_bytes', 100);

    $this->postJson('/converse/helper/web', webTurnPayload(extra: ['messages' => [
        ['id' => 'm0', 'role' => 'user', 'content' => 'Earlier'],
        ['id' => 'm1', 'role' => 'user', 'content' => [webImagePart(pngBytes().str_repeat("\0", 200))]],
    ]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['messages.1.content.0.source.value' => 'The attachment may not be larger than 100 B.']);
});

it('refuses files sent with the answer to an approval', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', [
        'threadId' => 'thread-1',
        'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]],
        'files' => [pngUpload()],
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('files');

    expect(Run::query()->count())->toBe(0)
        ->and(Storage::disk('attachments')->allFiles())->toBeEmpty();
});

it('lets an empty file list ride along with the answer to an approval', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', [
        'threadId' => 'thread-1',
        'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]],
        'files' => [],
    ])->assertJsonMissingValidationErrors('files');
});

it('refuses more files than the policy allows, however they are sent', function (int $parts, int $uploads): void {
    config()->set('converse.attachments.max_files', 1);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurnPayload(
        [...array_fill(0, $parts, webImagePart()), ['type' => 'text', 'text' => 'Look']],
        extra: ['files' => Collection::times($uploads, fn (): UploadedFile => pngUpload())->all()],
    ), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['files' => 'The turn may carry at most 1 attachment.']);

    expect(Run::query()->count())->toBe(0);
})->with([
    'sent file parts' => [2, 0],
    'uploads' => [0, 2],
    'one of each' => [1, 1],
]);

it('rejects sent file parts outside the upload policy before claiming a run', function (array $part, string $error): void {
    config()->set('converse.attachments.max_bytes', 100);

    PersistentMemoryAgent::fake();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload([
        ['type' => 'text', 'text' => 'Look at this'],
        $part,
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    expect(Run::query()->count())->toBe(0);

    PersistentMemoryAgent::assertNeverPrompted();
})->with([
    'too large' => [webImagePart(pngBytes().str_repeat("\0", 100)), 'messages.0.content.1.source.value'],
    'disallowed type' => [['type' => 'video', 'source' => ['type' => 'data', 'value' => base64_encode('1'), 'mimeType' => 'video/mp4']], 'messages.0.content.1.source.mimeType'],
    'undeclared type' => [['type' => 'image', 'source' => ['type' => 'data', 'value' => base64_encode(pngBytes())]], 'messages.0.content.1.source.mimeType'],
    'remote source' => [['type' => 'image', 'source' => ['type' => 'url', 'value' => 'https://example.com/receipt.png', 'mimeType' => 'image/png']], 'messages.0.content.1.source.type'],
    'unknown source' => [['type' => 'image', 'source' => ['type' => 'file', 'value' => 'receipt.png', 'mimeType' => 'image/png']], 'messages.0.content.1.source.type'],
    'invalid base64' => [['type' => 'image', 'source' => ['type' => 'data', 'value' => 'not base64!', 'mimeType' => 'image/png']], 'messages.0.content.1.source.value'],
    'contents of a disallowed type' => [webImagePart("\x7fELF\x02\x01\x01\0"), 'messages.0.content.1.source.value'],
    'contents unlike the declared type' => [webImagePart('Just some text.'), 'messages.0.content.1.source.value'],
    'declared type unlike the part' => [['type' => 'image', 'source' => ['type' => 'data', 'value' => base64_encode('%PDF-1.4'), 'mimeType' => 'application/pdf']], 'messages.0.content.1.source.mimeType'],
    'unknown part' => [['type' => 'binary', 'data' => '1'], 'messages.0.content.1.type'],
]);

it('names the size limit an attachment exceeds', function (string $contents): void {
    config()->set('converse.attachments.max_bytes', 100);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload([webImagePart($contents)]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['messages.0.content.0.source.value' => 'The attachment may not be larger than 100 B.']);
})->with([
    'by its encoded length' => [pngBytes().str_repeat("\0", 200)],
    'by its decoded length' => [pngBytes().str_repeat("\0", 101 - strlen(pngBytes()))],
]);

it('accepts an attachment exactly at the upload size limit', function (): void {
    config()->set('converse.attachments.max_bytes', strlen(pngBytes()));

    PersistentMemoryAgent::fake();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload([
        ['type' => 'text', 'text' => 'Look at this'],
        webImagePart(),
    ]))->assertAccepted();
});
