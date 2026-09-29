<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ApprovalStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Models\StoredApproval;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseApprovalStore;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->approvals = app(ApprovalStore::class);
    $this->thread = new Thread('telegram', 'C1', 'T1');
});

afterEach(function (): void {
    ConverseManager::useApprovalModel(StoredApproval::class);
});

function continuation(Thread $thread, ?string $user = 'U1'): ApprovalContinuation
{
    return new ApprovalContinuation(
        'support',
        $thread->encode(),
        $user,
        new Message($thread, 'Hello', new User('U1'), new DateTimeImmutable),
        'conversation-one',
        collect(['approval-one']),
        new SentMessage($thread, 'M1'),
    );
}

it('is bound as the database approval store', function (): void {
    expect($this->approvals)->toBeInstanceOf(DatabaseApprovalStore::class);
});

it('hands the paused turn to the user deciding it, once', function (): void {
    $continuation = continuation($this->thread);

    $this->approvals->put('secret', $continuation, 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('support'), 'U2'))->toBeNull()
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toEqual($continuation)
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeNull();
});

it('refuses a decision from another bot or thread', function (): void {
    $this->approvals->put('secret', continuation($this->thread), 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('other'), 'U1'))->toBeNull()
        ->and($this->approvals->consume('secret', new Thread('telegram', 'C2', 'T1', bot: 'support'), 'U1'))->toBeNull()
        ->and(StoredApproval::query()->count())->toBe(1);
});

it('lets anyone decide an approval a schedule requested', function (): void {
    $this->approvals->put('secret', continuation($this->thread, user: null), 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('support'), 'U9'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('keeps the paused turn encrypted at rest', function (): void {
    $this->approvals->put('secret', continuation($this->thread), 3600);

    expect(StoredApproval::query()->sole()->continuation)->not->toContain('Hello');
});

it('survives the cache being cleared', function (): void {
    $this->approvals->put('secret', continuation($this->thread), 3600);

    Cache::flush();

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('secret')
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('knows which approval a thread is waiting on until it expires', function (): void {
    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull();

    $this->approvals->put('older', continuation($this->thread), 3600);
    $this->travel(1)->second();
    $this->approvals->put('newer', continuation($this->thread), 60);

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('newer');

    $this->travel(61)->seconds();

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull();
});

it('lets a text reply decide only the newest approval while older buttons keep working', function (): void {
    $this->approvals->put('older', continuation($this->thread), 3600);
    $this->approvals->put('newer', continuation($this->thread), 3600);

    $this->approvals->consume('newer', $this->thread->withBot('support'), 'U1');

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull()
        ->and($this->approvals->consume('older', $this->thread->withBot('support'), 'U1'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('waits on a restored approval again', function (): void {
    $this->approvals->put('older', continuation($this->thread), 3600);
    $this->approvals->put('newer', continuation($this->thread), 3600);
    $this->approvals->put('older', continuation($this->thread), 3600);

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('older');
});

it('prunes expired approvals', function (): void {
    $this->approvals->put('expired', continuation($this->thread), 60);
    $this->approvals->put('fresh', continuation($this->thread), 3600);

    $this->travel(61)->seconds();
    $this->artisan('model:prune', ['--model' => [StoredApproval::class]]);

    expect(StoredApproval::query()->pluck('token')->all())->toBe(['fresh']);
});

it('stores approvals through a swapped model on the converse connection', function (): void {
    ConverseManager::useApprovalModel(StoredApprovalTestModel::class);

    $this->approvals->put('secret', continuation($this->thread), 3600);

    expect(StoredApprovalTestModel::query()->sole()->bot)->toBe('support');

    config()->set('converse.storage.connection', 'converse-testing');

    expect((new StoredApproval)->getConnectionName())->toBe('converse-testing');
});

it('refuses a row that holds no continuation', function (): void {
    StoredApproval::query()->create(['token' => 'broken', 'bot' => 'support', 'thread' => $this->thread->encode(), 'continuation' => Crypt::encrypt('nope'), 'expires_at' => now()->addHour()]);

    $this->approvals->consume('broken', $this->thread->withBot('support'), 'U1');
})->throws(ShouldNotHappenException::class, 'Approval [broken] holds no continuation.');

class StoredApprovalTestModel extends StoredApproval {}

it('hands the paused turn to nobody when another decision took it first', function (): void {
    $store = new class extends DatabaseApprovalStore
    {
        protected function canDecide(StoredApproval $approval, Thread $thread, string $user): bool
        {
            StoredApproval::query()->whereKey($approval->token)->delete();

            return true;
        }
    };

    $store->put('secret', continuation($this->thread), 3600);

    expect($store->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeNull();
});
