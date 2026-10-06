<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->store = app(ConversationStore::class);
    $this->thread = new Thread('telegram', 'C1', 'T1', bot: 'support');

    $this->store->putAgentConversation($this->thread, 'conversation-one');
});

function pausedTurn(Thread $thread, ?string $user = 'U1'): ApprovalContinuation
{
    return new ApprovalContinuation(
        $user,
        Message::make($thread, 'Hello', new User('U1'), new DateTimeImmutable),
        'conversation-one',
        new Approval('secret', [new ApprovalTool('approval-one', 'refund', [])]),
        new SentMessage($thread, 'M1'),
    );
}

it('hands the paused turn to the user deciding it, once', function (): void {
    $continuation = pausedTurn($this->thread);

    $this->store->putApproval($this->thread, 'secret', $continuation, 3600);

    expect($this->store->consumeApproval($this->thread, 'secret', 'U2'))->toBeNull()
        ->and($this->store->consumeApproval($this->thread, 'secret', 'U1'))->toEqual($continuation)
        ->and($this->store->consumeApproval($this->thread, 'secret', 'U1'))->toBeNull();
});

it('refuses a decision from another bot or thread', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 3600);

    expect($this->store->consumeApproval($this->thread->withBot('other'), 'secret', 'U1'))->toBeNull()
        ->and($this->store->consumeApproval(new Thread('telegram', 'C2', 'T1', bot: 'support'), 'secret', 'U1'))->toBeNull()
        ->and($this->store->pendingApproval($this->thread))->toBe('secret');
});

it('lets anyone decide an approval a schedule requested', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread, user: null), 3600);

    expect($this->store->consumeApproval($this->thread, 'secret', 'U9'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('keeps the paused turn encrypted at rest', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 3600);

    $column = json_decode(ThreadModel::query()->sole()->getRawOriginal('pending_approvals'), true);

    expect($column['secret']['continuation'])->not->toContain('Hello');
});

it('survives the cache being cleared', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 3600);

    Cache::flush();

    expect($this->store->pendingApproval($this->thread))->toBe('secret')
        ->and($this->store->consumeApproval($this->thread, 'secret', 'U1'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('knows which approval a thread is waiting on until it expires', function (): void {
    expect($this->store->pendingApproval($this->thread))->toBeNull();

    $this->store->putApproval($this->thread, 'older', pausedTurn($this->thread), 3600);
    $this->travel(1)->second();
    $this->store->putApproval($this->thread, 'newer', pausedTurn($this->thread), 60);

    expect($this->store->pendingApproval($this->thread))->toBe('newer');

    $this->travel(61)->seconds();

    expect($this->store->pendingApproval($this->thread))->toBeNull();
});

it('lets a text reply decide only the newest approval while older buttons keep working', function (): void {
    $this->store->putApproval($this->thread, 'older', pausedTurn($this->thread), 3600);
    $this->store->putApproval($this->thread, 'newer', pausedTurn($this->thread), 3600);

    $this->store->consumeApproval($this->thread, 'newer', 'U1');

    expect($this->store->pendingApproval($this->thread))->toBeNull()
        ->and($this->store->consumeApproval($this->thread, 'older', 'U1'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('keeps the newest approval awaiting a text reply when an older button is used', function (): void {
    $this->store->putApproval($this->thread, 'older', pausedTurn($this->thread), 3600);
    $this->store->putApproval($this->thread, 'newer', pausedTurn($this->thread), 3600);

    $this->store->consumeApproval($this->thread, 'older', 'U1');

    expect($this->store->pendingApproval($this->thread))->toBe('newer');
});

it('refuses to hand over an expired approval', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 60);

    $this->travel(61)->seconds();

    expect($this->store->consumeApproval($this->thread, 'secret', 'U1'))->toBeNull();
});

it('drops expired approvals when a thread is checked for one', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 60);

    $this->travel(61)->seconds();
    $this->store->pendingApproval($this->thread);

    expect(ThreadModel::query()->sole()->pending_approvals)->toBeEmpty();
});

it('waits on a restored approval again', function (): void {
    $this->store->putApproval($this->thread, 'older', pausedTurn($this->thread), 3600);
    $this->store->putApproval($this->thread, 'newer', pausedTurn($this->thread), 3600);
    $this->store->putApproval($this->thread, 'older', pausedTurn($this->thread), 3600);

    expect($this->store->pendingApproval($this->thread))->toBe('older');
});

it('drops expired approvals on the next request', function (): void {
    $this->store->putApproval($this->thread, 'expired', pausedTurn($this->thread), 60);

    $this->travel(61)->seconds();
    $this->store->putApproval($this->thread, 'fresh', pausedTurn($this->thread), 3600);

    expect(ThreadModel::query()->sole()->pending_approvals->keys()->all())->toBe(['fresh']);
});

it('leaves no pending approvals once the last one is decided', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 3600);
    $this->store->consumeApproval($this->thread, 'secret', 'U1');

    expect(ThreadModel::query()->sole()->pending_approvals)->toBeEmpty();
});

it('stores approvals on the existing thread row', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 3600);

    expect(ThreadModel::query()->sole())
        ->agent_conversation_id->toBe('conversation-one')
        ->pending_approvals->not->toBeNull();
});

it('creates the thread row when approval is requested before any other write', function (): void {
    $thread = new Thread('telegram', 'C9', 'T9', bot: 'support');

    $this->store->putApproval($thread, 'secret', pausedTurn($thread), 3600);

    expect($this->store->pendingApproval($thread))->toBe('secret');
});

it('forgets approvals when their thread is deleted', function (): void {
    $this->store->putApproval($this->thread, 'secret', pausedTurn($this->thread), 3600);

    ThreadModel::query()->sole()->delete();

    expect($this->store->pendingApproval($this->thread))->toBeNull()
        ->and($this->store->consumeApproval($this->thread, 'secret', 'U1'))->toBeNull();
});

it('fails loudly when an approval holds no continuation', function (): void {
    ThreadModel::query()->sole()->update([
        'pending_approvals' => [
            'broken' => ['continuation' => Crypt::encrypt('nope'), 'user' => null, 'expires_at' => now()->addHour()->getTimestamp(), 'awaiting_reply' => true],
        ],
    ]);

    $this->store->consumeApproval($this->thread, 'broken', 'U1');
})->throws(ShouldNotHappenException::class, 'Approval [broken] holds no continuation.');

it('keeps an approval it cannot decrypt', function (): void {
    ThreadModel::query()->sole()->update([
        'pending_approvals' => [
            'broken' => ['continuation' => 'not-encrypted', 'user' => null, 'expires_at' => now()->addHour()->getTimestamp(), 'awaiting_reply' => true],
        ],
    ]);

    expect(fn () => $this->store->consumeApproval($this->thread, 'broken', 'U1'))->toThrow(DecryptException::class)
        ->and($this->store->pendingApproval($this->thread))->toBe('broken');
});
