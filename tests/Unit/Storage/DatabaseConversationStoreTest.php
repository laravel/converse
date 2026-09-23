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

    $store->subscribe($thread, 'support');

    expect($store->isSubscribed($thread, 'support'))->toBeTrue()
        ->and($store->isSubscribed($thread, 'sales'))->toBeFalse();
});

it('reads legacy thread subscriptions for bot-scoped threads', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->subscribe($thread);

    expect($store->isSubscribed($thread, 'support'))->toBeTrue();

    $store->unsubscribe($thread, 'support');

    expect($store->isSubscribed($thread, 'support'))->toBeFalse();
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

    $store->putMeta($thread, 'step', 'supporting', 'support');
    $store->putMeta($thread, 'step', 'selling', 'sales');

    expect($store->meta($thread, 'support'))->toBe(['step' => 'supporting'])
        ->and($store->meta($thread, 'sales'))->toBe(['step' => 'selling'])
        ->and($store->meta($thread))->toBeEmpty();
});

it('stores one agent conversation per bot-bound thread', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($store->agentConversation('support', $thread))->toBeNull();

    $store->putAgentConversation('support', $thread, 'conversation-one');
    $store->putAgentConversation('sales', $thread, 'conversation-two');

    expect($store->agentConversation('support', $thread))->toBe('conversation-one')
        ->and($store->agentConversation('sales', $thread))->toBe('conversation-two');
});

it('inherits legacy meta until the bot owns its own', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'legacy', true);

    expect($store->meta($thread, 'support'))->toBe(['legacy' => true]);

    $store->putMeta($thread, 'step', 'supporting', 'support');
    $store->forgetMeta($thread, 'legacy', 'support');

    expect($store->meta($thread, 'support'))->toBe(['step' => 'supporting'])
        ->and($store->meta($thread))->toBe(['legacy' => true])
        ->and($store->meta($thread, 'sales'))->toBe(['legacy' => true]);
});

it('keeps reading legacy meta after a bot writes its own', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'shared', 'v1');
    $store->putMeta($thread, 'own', 'x', 'support');
    $store->putMeta($thread, 'shared', 'v2');

    expect($store->meta($thread, 'support'))->toBe(['shared' => 'v2', 'own' => 'x']);
});

it('serializes thread meta mutations with a bot-scoped lock', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    $coordination = Mockery::mock(ThreadCoordinator::class, [app('cache')])->makePartial();

    $coordination->shouldReceive('withMetaLock')
        ->twice()
        ->with($thread, 'support', Mockery::type(Closure::class))
        ->andReturnUsing(fn (Thread $thread, ?string $bot, Closure $callback): mixed => $callback());

    $store = new DatabaseConversationStore($coordination);

    $store->putMeta($thread, 'step', 'supporting', 'support');
    $store->forgetMeta($thread, 'step', 'support');

    expect($store->meta($thread, 'support'))->toBeEmpty();
});

it('keeps an unavailable attachment apart from the staged ones across a redelivery', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $message = new Message($thread, 'did you saw the audio?', new User('U1'), new DateTimeImmutable, id: 'M1');

    $message = $message->withAttachments(
        collect([new Attachment(AttachmentType::Document, mimeType: 'text/plain', name: 'notes.txt', disk: Attachment::defaultDisk(), path: 'converse/attachments/notes.txt')]),
        collect([new Attachment(AttachmentType::Audio, mimeType: 'audio/ogg', name: 'voice.ogg', unavailable: 'this bot cannot read audio files')]),
    );

    $store->appendUserMessage('demo', $message);

    [$pending] = $store->pendingMessages('demo', $thread);

    expect($pending->attachments())->toHaveCount(1)
        ->and($pending->attachments()[0]->name())->toBe('notes.txt')
        ->and($pending->unavailable())->toHaveCount(1)
        ->and($pending->unavailable()[0]->unavailable())->toBe('this bot cannot read audio files')
        ->and($pending->toContext())->toContain('unavailable="this bot cannot read audio files"');
});

it('stores a slash command once however often the platform redelivers it', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');
    $command = new Command($thread, 'deploy', new User('U1'), 'api', eventId: 'M1');

    $first = $store->storeCommand('demo', $command);
    $again = $store->storeCommand('demo', $command);

    $messages = $store->messages($thread, 'demo');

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

    $thread = new Thread('telegram', 'C1', 'T1');

    app(ConversationStore::class)->storeCommand('demo', new Command($thread, 'deploy', new User('U1'), eventId: 'M1'));

    expect($raced)->toBeTrue()
        ->and(MessageModel::query()->where('external_id', 'M1')->count())->toBe(1);
});

it('does not store an edit of a message the bot never routed', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');
    $event = new MessageUpdated(new Message($thread, 'Edited', new User('U1'), new DateTimeImmutable, id: 'M1', editedAt: new DateTimeImmutable));

    $store->updateUserMessage('demo', $event, create: false);

    expect($store->messages($thread, 'demo'))->toBeEmpty();
});

it('does not store an edit the bot made to its own message', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');
    $event = new MessageUpdated(new Message($thread, 'Edited', new User('U1', isBot: true, isSelf: true), new DateTimeImmutable, id: 'M1'));

    $store->updateUserMessage('demo', $event);

    expect($store->messages($thread, 'demo'))->toBeEmpty();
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

    $thread = new Thread('telegram', 'C1', 'T1');
    $event = new MessageUpdated(new Message($thread, 'Edited', new User('U1'), new DateTimeImmutable, id: 'M1'));

    app(ConversationStore::class)->updateUserMessage('demo', $event);

    expect($raced)->toBeTrue()
        ->and(MessageModel::query()->where('external_id', 'M1')->count())->toBe(1);
});

it('has nothing pending for a thread it has never seen', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($store->pendingMessages('demo', $thread))->toBeEmpty()
        ->and($store->hasPendingMessages('demo', $thread))->toBeFalse();
});

it('leaves a message that was never stored uncompleted', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');
    $message = new Message($thread, 'Hello', new User('U1'), new DateTimeImmutable, id: 'M1');

    $store->completeUserMessage('demo', $message);

    expect($message->storageId())->toBeNull()
        ->and(MessageModel::query()->count())->toBe(0);
});

it('reports a database failure instead of losing the turn', function (): void {
    Exceptions::fake();

    $store = app(ConversationStore::class);
    $sent = new SentMessage(new Thread('telegram', 'C1', 'T1'), 'M1');

    $store->storeBotMessage('demo', $sent, 'Deployed.');

    Schema::drop('converse_messages');

    $store->updateBotMessage('demo', $sent->thread(), $sent->id(), 'Deployed again.');
    $store->deleteBotMessage('demo', $sent->thread(), $sent->id());

    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(QueryException::class);
});

it('keeps paging past a cursor whose message was deleted', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    foreach (['1', '2', '3'] as $id) {
        $store->storeCommand('demo', new Command($thread, 'deploy', new User('U1'), $id, eventId: $id));
    }

    $store->deleteUserMessage('demo', new MessageDeleted($thread, '2', new User('U1')));

    expect(collect($store->messages($thread, 'demo', 5, '2'))->map(fn (Message $message): string => $message->text())->all())
        ->toBe(['/deploy 1']);
});
