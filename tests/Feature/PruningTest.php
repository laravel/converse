<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Actions\StageInboundAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');
    config()->set('converse.attachments.mime_types', ['text/plain']);
    config()->set('converse.storage.retention', 30);

    $this->fake = Converse::fake();
    $this->thread = new Thread('fake', 'C1', 'T1');

    DirectMessageHandler::$callback = null;

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');
});

afterEach(function (): void {
    ConverseManager::useThreadModel(ThreadModel::class);
});

function inboundText(): Message
{
    return Message::make(test()->thread, 'Hello', new User('U1'), new DateTimeImmutable)->withDirectMessage()->withId('10');
}

function inboundFile(string $id = 'F1', string $channel = 'C1'): Message
{
    $message = Message::make(
        thread: new Thread('fake', $channel, 'T1'),
        text: 'Here you go',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    )->withDirectMessage()->withId($id)->withAttachments(collect([new Attachment(
        type: AttachmentType::Document,
        mimeType: 'text/plain',
        id: $id,
        url: 'https://files.example.com/'.$id,
    )]));

    $message = app(StageInboundAttachmentsAction::class)->handle(test()->fake, $message);

    return $message;
}

function age(int $days): void
{
    $moment = Date::now()->subDays($days);

    ThreadModel::query()->update(['created_at' => $moment, 'updated_at' => $moment]);
    MessageModel::query()->withTrashed()->update(['created_at' => $moment]);
}

function prune(): void
{
    test()->artisan('model:prune', ['--model' => [ThreadModel::class]]);
}

it('prunes an idle thread with its transcript and its staged files', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    Converse::incoming('demo', inboundFile());

    $path = (string) MessageModel::query()->sole()->attachments[0]->path();

    expect(Storage::disk('attachments')->exists($path))->toBeTrue();

    age(60);
    prune();

    expect(ThreadModel::query()->count())->toBe(0)
        ->and(MessageModel::query()->withTrashed()->count())->toBe(0)
        ->and(Storage::disk('attachments')->exists($path))->toBeFalse()
        ->and(Storage::disk('attachments')->allFiles('converse/attachments'))->toBeEmpty()
        ->and(Storage::disk('attachments')->allDirectories('converse/attachments/fake'))->toBeEmpty();
});

it('leaves the staged files of another thread holding the same file alone', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    Converse::incoming('demo', inboundFile());

    age(60);

    Converse::incoming('demo', inboundFile(channel: 'C2'));

    $paths = MessageModel::query()->get()->map(fn (MessageModel $message): string => (string) $message->attachments[0]->path());

    expect($paths->unique())->toHaveCount(2);

    prune();

    expect(ThreadModel::query()->count())->toBe(1)
        ->and(Storage::disk('attachments')->exists($paths->first()))->toBeFalse()
        ->and(Storage::disk('attachments')->get($paths->last()))->toBe('hello world');
});

it('keeps a thread that was active within the retention period', function (): void {
    $this->fake->withAttachmentContents('F1', 'hello world');

    Converse::incoming('demo', inboundFile());

    $path = (string) MessageModel::query()->sole()->attachments[0]->path();

    age(10);
    prune();

    expect(ThreadModel::query()->count())->toBe(1)
        ->and(MessageModel::query()->count())->toBe(1)
        ->and(Storage::disk('attachments')->exists($path))->toBeTrue();
});

it('keeps the threads of today when the configured retention is blank', function (): void {
    config()->set('converse.storage.retention', '');

    Converse::incoming('demo', inboundText());

    prune();

    expect(ThreadModel::query()->count())->toBe(1)
        ->and(MessageModel::query()->count())->toBe(1);
});

it('prunes the soft deleted messages of an idle thread', function (): void {
    Converse::incoming('demo', inboundText());

    MessageModel::query()->sole()->delete();

    age(60);
    prune();

    expect(ThreadModel::query()->count())->toBe(0)
        ->and(MessageModel::query()->withTrashed()->count())->toBe(0);
});

it('prunes a thread whose attachments were never staged', function (): void {
    config()->set('converse.attachments.mime_types', ['image/png']);

    $this->fake->withAttachmentContents('F1', 'hello world');

    Converse::incoming('demo', inboundFile());

    expect(MessageModel::query()->sole()->attachments[0]->unavailable())->not->toBeNull();

    age(60);
    prune();

    expect(MessageModel::query()->withTrashed()->count())->toBe(0);
});

it('never deletes files stored outside the staged attachments path', function (): void {
    Storage::disk('attachments')->put('reports/invoice.pdf', '%PDF-1.4');

    Converse::bot('demo')->thread('fake', 'C1', 'T1')
        ->sendAttachment(Attachment::fromStorage('reports/invoice.pdf', 'attachments'));

    age(60);
    prune();

    expect(MessageModel::query()->withTrashed()->count())->toBe(0)
        ->and(Storage::disk('attachments')->exists('reports/invoice.pdf'))->toBeTrue();
});

it('keeps an old thread whose last message is recent', function (): void {
    Converse::incoming('demo', inboundText());

    age(400);

    Converse::incoming('demo', Message::make($this->thread, 'Still here', new User('U1'), new DateTimeImmutable)->withDirectMessage()->withId('11'));

    prune();

    expect(ThreadModel::query()->count())->toBe(1)
        ->and(MessageModel::query()->count())->toBe(2);
});

it('keeps subscribed threads however idle they are', function (): void {
    Converse::bot('demo')->thread('fake', 'C2')->subscribe();

    age(400);
    prune();

    expect(ThreadModel::query()->count())->toBe(1);
});

it('keeps a thread with recent runs and prunes one whose runs are old', function (): void {
    $runs = app(RunStore::class);
    $active = new Thread('web', 'user:1', 'active', directMessage: true, bot: 'demo');
    $stale = new Thread('web', 'user:1', 'stale', directMessage: true, bot: 'demo');

    Date::setTestNow(now()->subDays(40));
    $runs->claim($active, 'run-old-active', 30);
    $runs->finish('run-old-active', RunStatus::Completed);
    $runs->claim($stale, 'run-old-stale', 30);
    $runs->finish('run-old-stale', RunStatus::Completed);
    Date::setTestNow();

    $runs->claim($active, 'run-new', 30);

    $this->artisan('model:prune', ['--model' => [ThreadModel::class]]);

    expect(ThreadModel::query()->pluck('external_id')->all())->toBe([$active->externalId()])
        ->and(Run::query()->pluck('id')->sort()->values()->all())->toBe(['run-new', 'run-old-active']);
});

it('prunes the events of runs that finished before the retention period', function (): void {
    $runs = app(RunStore::class);
    $thread = new Thread('web', 'user:1', 'active', directMessage: true, bot: 'demo');

    Date::setTestNow(now()->subDays(40));
    $runs->claim($thread, 'run-old', 30);
    $runs->append('run-old', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $runs->finish('run-old', RunStatus::Completed);
    Date::setTestNow(now()->addDays(20));
    $runs->claim($thread, 'run-recent', 30);
    $runs->append('run-recent', [['type' => 'RUN_STARTED']]);
    $runs->finish('run-recent', RunStatus::Completed);
    Date::setTestNow();

    $runs->claim($thread, 'run-live', 0);
    $runs->append('run-live', [['type' => 'RUN_STARTED']]);
    Run::query()->whereKey('run-live')->update(['created_at' => now()->subDays(40)]);

    $this->artisan('model:prune', ['--model' => [ThreadEvent::class]]);

    expect(ThreadEvent::query()->pluck('run_id')->sort()->values()->all())->toBe(['run-live', 'run-recent'])
        ->and(ThreadEvent::query()->orderBy('sequence')->pluck('sequence')->all())->toBe([3, 4])
        ->and(app(RunStore::class)->lastEventSequence($thread))->toBe(4)
        ->and(Run::query()->count())->toBe(3);
});

it('prunes the events of runs abandoned before the retention period', function (): void {
    $runs = app(RunStore::class);

    Date::setTestNow(now()->subDays(40));
    $runs->claim(new Thread('web', 'user:1', 'abandoned', directMessage: true, bot: 'demo'), 'run-abandoned', 30);
    $runs->append('run-abandoned', [['type' => 'RUN_STARTED']]);
    Date::setTestNow(now()->addDays(38));
    $runs->claim(new Thread('web', 'user:1', 'stale', directMessage: true, bot: 'demo'), 'run-stale', 30);
    $runs->append('run-stale', [['type' => 'RUN_STARTED']]);
    Date::setTestNow();

    $this->artisan('model:prune', ['--model' => [ThreadEvent::class]]);

    expect(ThreadEvent::query()->pluck('run_id')->all())->toBe(['run-stale'])
        ->and(Run::query()->whereNull('finished_at')->count())->toBe(2);
});

it('prunes threads and their events against one retention cutoff', function (): void {
    ConverseManager::useThreadModel(PruningTestThread::class);
    $runs = app(RunStore::class);
    $thread = new Thread('web', 'user:1', 'weekly', directMessage: true, bot: 'demo');

    Date::setTestNow(now()->subDays(10));
    $runs->claim($thread, 'run-week-old', 30);
    $runs->append('run-week-old', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $runs->finish('run-week-old', RunStatus::Completed);
    Date::setTestNow();

    $this->artisan('model:prune', ['--model' => [ThreadEvent::class]]);

    expect(ThreadEvent::query()->count())->toBe(0);

    $this->artisan('model:prune', ['--model' => [PruningTestThread::class]]);

    expect(ThreadModel::query()->count())->toBe(0);
});

it('prunes a stale web thread and its events with the one scheduled call the readme documents', function (): void {
    $runs = app(RunStore::class);
    $thread = new Thread('web', 'user:1', 'stale', directMessage: true, bot: 'demo');

    Date::setTestNow(now()->subDays(40));
    $runs->claim($thread, 'run-old', 30);
    $runs->append('run-old', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $runs->finish('run-old', RunStatus::Completed);
    Date::setTestNow();

    $this->artisan('model:prune', ['--model' => [ThreadEvent::class, ThreadModel::class]])->assertSuccessful();

    expect(ThreadEvent::query()->count())->toBe(0)
        ->and(ThreadModel::query()->count())->toBe(0);
});

class PruningTestThread extends ThreadModel
{
    public static function retentionCutoff(): CarbonInterface
    {
        return Date::now()->subWeek();
    }
}
