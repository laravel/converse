<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageRole;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->fake = Converse::fake();
    $this->handled = [];
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();
    };

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');

    $this->thread = new Thread('fake', 'C1', 'T1');
    $this->user = new User('U1', name: 'Uma');
});

afterEach(function (): void {
    DatabaseConversationStore::useThreadModel(ThreadModel::class);
    DatabaseConversationStore::useMessageModel(MessageModel::class);
});

it('persists inbound messages', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    $row = MessageModel::query()->sole();

    expect($this->handled)->toBe(['Hello'])
        ->and($row->role)->toBe(MessageRole::User)
        ->and($row->getAttribute('external_id'))->toBe('10')
        ->and($row->getAttribute('text'))->toBe('Hello')
        ->and($row->getAttribute('external_user')['id'])->toBe('U1')
        ->and($row->status)->toBe(MessageStatus::Completed)
        ->and($row->thread->getAttribute('bot'))->toBe('demo')
        ->and($row->thread->getAttribute('updated_at'))->not->toBeNull();
});

it('ignores replayed messages even after the cache is flushed', function (): void {
    $message = fn (): Message => new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10');

    Converse::incoming('demo', $message());
    Cache::flush();
    Converse::incoming('demo', $message());

    expect($this->handled)->toBe(['Hello'])
        ->and(MessageModel::query()->count())->toBe(1);
});

it('reprocesses an edited message and resets its row', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e1'));
    Converse::incoming('demo', new Message($this->thread, 'Hello!', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable));

    $row = MessageModel::query()->sole();

    expect($this->handled)->toBe(['Hello', 'Hello!'])
        ->and($row->getAttribute('text'))->toBe('Hello!')
        ->and($row->getAttribute('external_edited_at'))->not->toBeNull()
        ->and($row->status)->toBe(MessageStatus::Completed);
});

it('processes messages after the cache is flushed away', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'First', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Cache::flush();
    Converse::incoming('demo', new Message($this->thread, 'Second', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    expect($this->handled)->toBe(['First', 'Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('recovers a queued turn after the cache is flushed away', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    Converse::incoming('demo', new Message($this->thread, 'First', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Cache::flush();
    Converse::incoming('demo', new Message($this->thread, 'Second', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 2);

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle(app(ConcurrencyManager::class));

    expect($this->handled)->toBe(['Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('leaves a message pending when an edit lands mid-processing', function (): void {
    $store = app(ConversationStore::class);
    $message = new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, id: '10');

    $store->queueUserMessage($message->withThread($message->thread()->withBot('demo')));
    $store->queueUserMessage(new Message($this->thread->withBot('demo'), 'Hello!', $this->user, new DateTimeImmutable, id: '10', editedAt: new DateTimeImmutable));
    $store->completeUserMessage($message->withThread($message->thread()->withBot('demo')));

    expect(MessageModel::query()->sole()->status)->toBe(MessageStatus::Pending);
});

it('records commands in the transcript', function (): void {
    Converse::incoming('demo', new Command($this->thread, 'start', $this->user, 'hello', eventId: 'c1'));

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('/start hello')
        ->and($row->role)->toBe(MessageRole::User)
        ->and($row->status)->toBe(MessageStatus::Completed);
});

it('applies message updates and deletes to the transcript', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    Converse::incoming('demo', new MessageUpdated(
        new Message($this->thread, 'Edited', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable),
    ));

    expect(MessageModel::query()->sole()->getAttribute('text'))->toBe('Edited');

    Converse::incoming('demo', new MessageDeleted($this->thread, '10', $this->user, eventId: 'e3', isDirectMessage: true));

    expect(MessageModel::query()->count())->toBe(0)
        ->and(MessageModel::withTrashed()->count())->toBe(1);
});

it('preserves the stored text of a deleted message', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'hello there', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    Converse::incoming('demo', new MessageDeleted($this->thread, '10', $this->user, eventId: 'd1', isDirectMessage: true));

    $row = MessageModel::withTrashed()->sole();

    expect($row->getAttribute('text'))->toBe('hello there')
        ->and($row->getAttribute('deleted_at'))->not->toBeNull();
});

it('records outbound messages', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $thread->send('Hi there');

    $row = MessageModel::query()->sole();

    expect($row->role)->toBe(MessageRole::Bot)
        ->and($row->getAttribute('text'))->toBe('Hi there')
        ->and($row->getAttribute('external_user')['is_self'])->toBeTrue()
        ->and($row->status)->toBe(MessageStatus::Completed)
        ->and($row->thread->type)->toBe(ThreadType::Channel);
});

it('classifies outbound direct-message threads', function (): void {
    Converse::bot('demo')->directMessage('fake', $this->user)->send('Your export is ready.');

    expect(MessageModel::query()->sole()->thread->type)->toBe(ThreadType::DirectMessage);
});

it('keeps an inbound direct-message thread typed when the bot replies through a bare thread', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    Converse::bot('demo')->thread('fake', 'C1', 'T1')->send('Hi back');

    expect(ThreadModel::query()->sole()->type)->toBe(ThreadType::DirectMessage);
});

it('classifies inbound direct-message threads', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    expect(MessageModel::query()->sole()->thread->type)->toBe(ThreadType::DirectMessage);
});

it('records a card send using its fallback text', function (): void {
    Converse::bot('demo')->thread('fake', 'C1', 'T1')->send(Card::make('Approval required'));

    expect(MessageModel::query()->sole()->getAttribute('text'))->toBe('Approval required');
});

it('applies outbound edits and deletes to the transcript', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $sent = $thread->send('Hi');
    $sent->edit('Bye');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('Bye')
        ->and($row->getAttribute('external_edited_at'))->not->toBeNull();

    $sent->delete();

    expect(MessageModel::query()->count())->toBe(0)
        ->and(MessageModel::withTrashed()->count())->toBe(1);
});

it('does not fail a delivered send when the transcript write fails', function (): void {
    Exceptions::fake();
    Schema::drop('converse_messages');

    $sent = Converse::bot('demo')->thread('fake', 'C1', 'T1')->send('Hi');

    expect($sent)->toBeInstanceOf(SentMessage::class);
    Exceptions::assertReported(QueryException::class);
});

it('reads thread history from the database on any platform', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($this->thread, 'Question', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    $thread->send('Answer');

    $newest = collect($thread->messages());

    expect($newest->map(fn (Message $message): string => $message->text())->all())->toBe(['Answer', 'Question'])
        ->and($newest->last()->user()->id())->toBe('U1');
});

it('seeks the database transcript with a cursor instead of scanning it', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    foreach (range(1, 5) as $index) {
        Converse::incoming('demo', new Message($this->thread, "Message {$index}", $this->user, new DateTimeImmutable, isDirectMessage: true, id: (string) $index));
    }

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(collect($thread->messages(2, '3'))->map(fn (Message $message): string => $message->text())->all())->toBe(['Message 2', 'Message 1'])
        ->and(collect($thread->messages(2, 'unknown'))->all())->toBeEmpty()
        ->and($queries)->toBeLessThan(12);
});

it('reads channel history across every thread in the channel', function (): void {
    Converse::incoming('demo', new Message(new Thread('fake', 'C1', 'T1'), 'One', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new Thread('fake', 'C1', 'T2'), 'Two', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message(new Thread('fake', 'C9', 'T1'), 'Elsewhere', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '3'));
    Converse::incoming('demo', new Message(new Thread('fake', 'C12', 'T1'), 'Sibling', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '4'));

    $channel = new Thread('fake', 'C1', bot: 'demo');

    expect(collect($channel->messages())->map(fn (Message $message): string => $message->text())->all())->toBe(['Two', 'One']);
});

it('scopes channel history when the channel id holds like wildcards', function (): void {
    Converse::incoming('demo', new Message(new Thread('fake', 'C_1', 'T1'), 'Underscore', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new Thread('fake', 'CX1', 'T1'), 'Decoy', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    $channel = new Thread('fake', 'C_1', bot: 'demo');

    expect(collect($channel->messages())->map(fn (Message $message): string => $message->text())->all())->toBe(['Underscore']);
});

it('stores a bare channel id for channel-level threads', function (): void {
    Converse::incoming('demo', new Message(new Thread('fake', 'C1', 'T1'), 'Threaded', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new Thread('fake', 'C1'), 'Root', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    expect(DB::table('converse_threads')->orderBy('id')->pluck('external_id')->all())->toBe(['C1:T1', 'C1']);
});

it('reads channel history across both threaded and channel-level rows', function (): void {
    Converse::incoming('demo', new Message(new Thread('fake', 'C1', 'T1'), 'Threaded', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new Thread('fake', 'C1'), 'Root', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message(new Thread('fake', 'C12'), 'Sibling', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '3'));

    $channel = new Thread('fake', 'C1', bot: 'demo');

    expect(collect($channel->messages())->map(fn (Message $message): string => $message->text())->all())->toBe(['Root', 'Threaded']);
});

it('handles a redelivered plain message once', function (): void {
    $message = fn (): Message => new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e1');

    Converse::incoming('demo', $message());
    Converse::incoming('demo', $message());

    expect($this->handled)->toBe(['Hello']);
});

it('handles a redelivered edit once but reprocesses a genuine later edit', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e1'));

    $edit = fn (): Message => new Message($this->thread, 'Hello!', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable('2026-01-01T00:00:00Z'));

    Converse::incoming('demo', $edit());
    Converse::incoming('demo', $edit());

    Converse::incoming('demo', new Message($this->thread, 'Hello!!', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e3', editedAt: new DateTimeImmutable('2026-01-01T00:00:00Z')));

    expect($this->handled)->toBe(['Hello', 'Hello!', 'Hello!!']);
});

it('restores direct message mentions from the transcript without losing either flag', function (): void {
    Converse::incoming('demo', new Message($this->thread, 'hey @bot', $this->user, new DateTimeImmutable, isMention: true, isDirectMessage: true, id: '10'));

    $restored = app(ConversationStore::class)->messages($this->thread->withBot('demo'))->sole();

    expect($restored->isMention())->toBeTrue()
        ->and($restored->isDirectMessage())->toBeTrue()
        ->and(ThreadModel::query()->sole()->isDirectMessage())->toBeTrue();
});

it('lists the most recent profile of each human user', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($this->thread, 'Hi', new User('U1', name: 'First Name'), new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message($this->thread, 'Hi again', new User('U1', name: 'Renamed'), new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message($this->thread, 'Hey', new User('U2'), new DateTimeImmutable, isDirectMessage: true, id: '3'));
    $thread->send('Welcome');

    $users = $thread->users();

    expect(collect($users)->map(fn (User $user): string => $user->id())->all())->toBe(['U2', 'U1'])
        ->and($users[1]->name())->toBe('Renamed');
});

it('rejects expired approvals at consumption time', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $continuation = new ApprovalContinuation(
        'demo',
        $this->thread->encode(),
        'U1',
        new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable),
        'conversation-one',
        new Approval('secret', [new ApprovalTool('approval-one', 'refund', [])]),
        new SentMessage($this->thread, 'M1'),
    );

    $coordination->putApproval('secret', $continuation);
    $this->travel(2)->hours();

    expect($coordination->consumeApproval('secret', $this->thread->withBot('demo'), 'U1'))->toBeNull();
});

it('resolves the database conversation store and honors a swapped binding', function (): void {
    expect(app(ConversationStore::class))->toBeInstanceOf(DatabaseConversationStore::class);

    $custom = new class(app(ThreadCoordinator::class)) extends DatabaseConversationStore {};

    app()->singleton(ConversationStore::class, fn (): ConversationStore => $custom);

    expect(app(ConversationStore::class))->toBe($custom);
});

it('publishes the package migrations', function (): void {
    expect(ServiceProvider::$publishGroups)->toHaveKey('converse-migrations');
});

it('uses the configured storage connection for transcript models', function (): void {
    config()->set('database.connections.converse-testing', config()->array('database.connections.testing'));
    config()->set('converse.storage.connection', 'converse-testing');

    expect((new ThreadModel)->getConnectionName())->toBe('converse-testing')
        ->and((new MessageModel)->getConnectionName())->toBe('converse-testing');
});

it('stores rows through swapped custom models', function (): void {
    DatabaseConversationStore::useThreadModel(TranscriptTestThread::class);
    DatabaseConversationStore::useMessageModel(TranscriptTestMessage::class);

    Converse::incoming('demo', new Message($this->thread, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    expect(TranscriptTestMessage::query()->sole()->thread)->toBeInstanceOf(TranscriptTestThread::class)
        ->and($this->handled)->toBe(['Hello']);
});

class TranscriptTestThread extends ThreadModel {}

class TranscriptTestMessage extends MessageModel {}
