<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('tracks thread subscriptions', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($store->isSubscribed($thread))->toBeFalse();

    $store->subscribe($thread);

    expect($store->isSubscribed($thread))->toBeTrue();

    $store->unsubscribe($thread);

    expect($store->isSubscribed($thread))->toBeFalse();
});

it('isolates thread subscriptions between bots', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->subscribe($thread->withBot('support'));

    expect($store->isSubscribed($thread->withBot('support')))->toBeTrue()
        ->and($store->isSubscribed($thread->withBot('sales')))->toBeFalse();
});

it('reads legacy thread subscriptions for bot-scoped threads', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->subscribe($thread);

    expect($store->isSubscribed($thread->withBot('support')))->toBeTrue();

    $store->unsubscribe($thread->withBot('support'));

    expect($store->isSubscribed($thread->withBot('support')))->toBeFalse();
});

it('stores arbitrary thread meta', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'step', 'awaiting-approval');
    $store->putMeta($thread, 'order', 1042);

    expect($store->meta($thread))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $store->forgetMeta($thread, 'step');

    expect($store->meta($thread))->toBe(['order' => 1042]);
});

it('isolates arbitrary thread meta between bots', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread->withBot('support'), 'step', 'supporting');
    $store->putMeta($thread->withBot('sales'), 'step', 'selling');

    expect($store->meta($thread->withBot('support')))->toBe(['step' => 'supporting'])
        ->and($store->meta($thread->withBot('sales')))->toBe(['step' => 'selling'])
        ->and($store->meta($thread))->toBeEmpty();
});

it('stores one agent conversation per bot-bound thread', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($store->agentConversation($thread->withBot('support')))->toBeNull();

    $store->putAgentConversation($thread->withBot('support'), 'conversation-one');
    $store->putAgentConversation($thread->withBot('sales'), 'conversation-two');

    expect($store->agentConversation($thread->withBot('support')))->toBe('conversation-one')
        ->and($store->agentConversation($thread->withBot('sales')))->toBe('conversation-two');
});

it('inherits legacy meta until the bot owns its own', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'legacy', true);

    expect($store->meta($thread->withBot('support')))->toBe(['legacy' => true]);

    $store->putMeta($thread->withBot('support'), 'step', 'supporting');
    $store->forgetMeta($thread->withBot('support'), 'legacy');

    expect($store->meta($thread->withBot('support')))->toBe(['step' => 'supporting'])
        ->and($store->meta($thread))->toBe(['legacy' => true])
        ->and($store->meta($thread->withBot('sales')))->toBe(['legacy' => true]);
});

it('keeps reading legacy meta after a bot writes its own', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'shared', 'v1');
    $store->putMeta($thread->withBot('support'), 'own', 'x');
    $store->putMeta($thread, 'shared', 'v2');

    expect($store->meta($thread->withBot('support')))->toBe(['shared' => 'v2', 'own' => 'x']);
});

it('serializes thread meta mutations with a bot-scoped lock', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    $coordination = Mockery::mock(ThreadCoordinator::class, [app('cache')->store()])->makePartial();

    $coordination->shouldReceive('withMetaLock')
        ->twice()
        ->with(Mockery::on(fn (Thread $locked): bool => $locked->bot() === 'support' && $locked->encode() === $thread->encode()), Mockery::type(Closure::class))
        ->andReturnUsing(fn (Thread $thread, Closure $callback): mixed => $callback());

    $store = new DatabaseConversationStore($coordination);

    $store->putMeta($thread->withBot('support'), 'step', 'supporting');
    $store->forgetMeta($thread->withBot('support'), 'step');

    expect($store->meta($thread->withBot('support')))->toBeEmpty();
});

it('keeps an unavailable attachment apart from the staged ones across a redelivery', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');

    $message = Message::make($thread, 'did you saw the audio?', new User('U1'), new DateTimeImmutable)->withId('M1');

    $message = $message->withAttachments(
        collect([new Attachment(AttachmentType::Document, mimeType: 'text/plain', name: 'notes.txt', disk: Attachment::defaultDisk(), path: 'converse/attachments/notes.txt')]),
        collect([new Attachment(AttachmentType::Audio, mimeType: 'audio/ogg', name: 'voice.ogg', unavailable: 'this bot cannot read audio files')]),
    );

    $store->queueUserMessage($message);

    [$pending] = $store->pendingMessages($thread);

    expect($pending->attachments())->toHaveCount(1)
        ->and($pending->attachments()[0]->name())->toBe('notes.txt')
        ->and($pending->unavailableAttachments())->toHaveCount(1)
        ->and($pending->unavailableAttachments()[0]->unavailable())->toBe('this bot cannot read audio files')
        ->and($pending->toContext())->toContain('unavailable="this bot cannot read audio files"');
});

it('stores a slash command once however often the platform redelivers it', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');
    $command = new Command($thread, 'deploy', new User('U1'), 'api', eventId: 'M1');

    $first = $store->storeCommand($command);
    $again = $store->storeCommand($command);

    $messages = $store->messages($thread);

    expect($first)->toBeTrue()
        ->and($again)->toBeFalse()
        ->and($messages)->toHaveCount(1)
        ->and($messages->first()?->text())->toBe('/deploy api');
});

it('absorbs a command another worker stored at the same moment', function (): void {
    $raced = false;

    MessageModel::creating(function (MessageModel $message) use (&$raced): void {
        if ($raced) {
            return;
        }

        $raced = true;

        DB::table('converse_messages')->insert($message->getAttributes());
    });

    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');

    app(ConversationStore::class)->storeCommand(new Command($thread, 'deploy', new User('U1'), eventId: 'M1'));

    expect($raced)->toBeTrue()
        ->and(MessageModel::query()->where('external_id', 'M1')->count())->toBe(1);
});

it('does not store an edit of a message the bot never routed', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');
    $event = new MessageUpdated(Message::make($thread, 'Edited', new User('U1'), new DateTimeImmutable)->withId('M1')->withEditedAt(new DateTimeImmutable));

    $store->updateUserMessage($event);

    expect($store->messages($thread))->toBeEmpty();
});

it('does not store an edit the bot made to its own message', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');
    $event = new MessageUpdated(Message::make($thread, 'Edited', new User('U1', isBot: true, isSelf: true), new DateTimeImmutable)->withId('M1'));

    $store->storeUserMessage($event);

    expect($store->messages($thread))->toBeEmpty();
});

it('absorbs an edit another worker stored at the same moment', function (): void {
    $raced = false;

    MessageModel::creating(function (MessageModel $message) use (&$raced): void {
        if ($raced) {
            return;
        }

        $raced = true;

        DB::table('converse_messages')->insert($message->getAttributes());
    });

    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');
    $event = new MessageUpdated(Message::make($thread, 'Edited', new User('U1'), new DateTimeImmutable)->withId('M1'));

    app(ConversationStore::class)->storeUserMessage($event);

    expect($raced)->toBeTrue()
        ->and(MessageModel::query()->where('external_id', 'M1')->count())->toBe(1);
});

it('has nothing pending for a thread it has never seen', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');

    expect($store->pendingMessages($thread))->toBeEmpty()
        ->and($store->hasPendingMessages($thread))->toBeFalse();
});

it('leaves a message that was never stored uncompleted', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');
    $message = Message::make($thread, 'Hello', new User('U1'), new DateTimeImmutable)->withId('M1');

    $store->completeUserMessage($message);

    expect($message->storageId())->toBeNull()
        ->and(MessageModel::query()->count())->toBe(0);
});

it('reports a database failure instead of losing the turn', function (): void {
    Exceptions::fake();

    $store = app(ConversationStore::class);
    $sent = new SentMessage(new Thread('telegram', 'C1', 'T1', bot: 'demo'), 'M1');

    $store->storeBotMessage($sent, 'Deployed.');

    Schema::drop('converse_messages');

    $store->updateBotMessage($sent->thread(), $sent->id(), 'Deployed again.');
    $store->deleteBotMessage($sent->thread(), $sent->id());

    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(QueryException::class);
});

it('keeps paging past a cursor whose message was deleted', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1', bot: 'demo');

    foreach (['1', '2', '3'] as $id) {
        $store->storeCommand(new Command($thread, 'deploy', new User('U1'), $id, eventId: $id));
    }

    $store->deleteUserMessage(new MessageDeleted($thread, '2', new User('U1')));

    expect(collect($store->messages($thread, 5, '2'))->map(fn (Message $message): string => $message->text())->all())
        ->toBe(['/deploy 1']);
});
