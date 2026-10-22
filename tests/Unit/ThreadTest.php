<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Actions\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\ReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('sends native ephemeral messages to the thread user', function (): void {
    $driver = new NativeEphemeralThreadDriver(['name' => 'slack']);
    bindConnection($driver, 'slack');
    $thread = new Thread('slack', 'C1', 'T1', new User('U1'));

    $message = $thread->sendEphemeral('Private');

    expect($message->id())->toBe('ephemeral-1')
        ->and($driver->ephemeral)->toHaveCount(1)
        ->and($driver->ephemeral[0]['to']->id())->toBe('U1')
        ->and($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toBeEmpty();
});

it('falls back to a direct message when ephemeral messages are unsupported', function (): void {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    bindConnection($driver, 'telegram');
    $thread = new Thread('telegram', 'C1', 'T1', new User('U1'));

    $message = $thread->sendEphemeral('Private');

    expect($driver->opened)->toBe(['U1'])
        ->and($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['thread']->connection())->toBe('telegram')
        ->and($driver->sent[0]['thread']->channel()->id())->toBe('direct-U1')
        ->and($driver->sent[0]['content'])->toBe('Private')
        ->and($message->thread())->toEqual($driver->sent[0]['thread']);
});

it('uses the current direct message when ephemeral messages are unsupported', function (): void {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    bindConnection($driver, 'telegram');
    $thread = new Thread('telegram', 'U1', directMessage: true);

    $thread->sendEphemeral('Private');

    expect($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['thread'])->toEqual($thread);
});

it('requires an user when an ephemeral message must open a direct message', function (): void {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    bindConnection($driver, 'telegram');
    $thread = new Thread('telegram', 'C1');

    expect(fn (): SentMessage => $thread->sendEphemeral('Private'))
        ->toThrow(UnsupportedCapabilityException::class, 'Unable to send an ephemeral message without a recipient.')
        ->and($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toBeEmpty();
});

it('throws rather than posting publicly when direct messages are unsupported', function (): void {
    $driver = new ThreadDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1', user: new User('U1'));

    expect(fn (): SentMessage => $thread->sendEphemeral('Private'))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support ephemeral messages or direct messages.')
        ->and($driver->sent)->toBeEmpty();
});

it('deletes messages and removes reactions through supported drivers', function (): void {
    $driver = new MutableThreadDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1');
    $message = new SentMessage($thread, 'M1');

    $message->delete();
    $message->removeReaction(Emoji::ThumbsUp);

    expect($driver->deleted)->toBe([[$thread, 'M1']])
        ->and($driver->removedReactions)->toBe([[$thread, 'M1', Emoji::ThumbsUp]]);
});

it('rejects unavailable message mutations', function (): void {
    $driver = new ThreadDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1');
    $message = new SentMessage($thread, 'M1');

    expect(fn () => $message->delete())
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support deleting messages.')
        ->and(fn (): SentMessage => $message->edit('Updated'))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support editing messages.')
        ->and(fn () => $message->removeReaction(Emoji::ThumbsUp))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support removing reactions.');
});

it('rejects a custom action whose contract backs no capability', function (): void {
    bindConnection(new ThreadDriver(['name' => 'custom']), 'custom');

    expect(fn () => new PollAction()->handle(new Thread('custom', 'C1')))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support ['.SupportsPolls::class.'].');
});

it('reacts to any message in the thread', function (): void {
    $driver = new ReactingDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1');

    $thread->addReaction('M1', Emoji::ThumbsUp);
    $thread->removeReaction('M1', Emoji::ThumbsUp);

    expect($driver->reactions[0][0])->toBe($thread)
        ->and($driver->reactions[0][1])->toBe('M1')
        ->and($driver->reactions[0][2])->toBe(Emoji::ThumbsUp)
        ->and($driver->removedReactions[0][1])->toBe('M1');
});

it('reports the capabilities of the active driver', function (): void {
    bindConnection(new ThreadDriver(['name' => 'bare']), 'bare');
    bindConnection(new MutableThreadDriver(['name' => 'mutable']), 'mutable');
    bindConnection(new NativeEphemeralThreadDriver(['name' => 'ephemeral']), 'ephemeral');

    $bare = new Thread('bare', 'C1');
    $mutable = new Thread('mutable', 'C1');
    $ephemeral = new Thread('ephemeral', 'C1');

    expect(array_filter(Capability::cases(), $bare->supports(...)))->toBeEmpty()
        ->and($mutable->supports(Capability::DeleteMessage))->toBeTrue()
        ->and($mutable->supports(Capability::AddReaction))->toBeTrue()
        ->and($mutable->supports(Capability::RemoveReaction))->toBeTrue()
        ->and($mutable->supports(Capability::EditMessage))->toBeFalse()
        ->and($ephemeral->supports(Capability::SendEphemeralMessage))->toBeTrue()
        ->and($ephemeral->supports(Capability::OpenDirectMessage))->toBeTrue();
});

it('reports the capabilities of the fake driver', function (): void {
    Converse::fake();

    $fake = new Thread('fake', 'C1');

    expect($fake->supports(Capability::EditMessage))->toBeTrue()
        ->and($fake->supports(Capability::GetUser))->toBeTrue()
        ->and($fake->supports(Capability::ListMessages))->toBeFalse();
});

it('collects deduplicated human users from the thread history', function (): void {
    $driver = new HistoryThreadDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1');

    expect($thread->users()->map(fn (User $user): string => $user->id())->all())->toBe(['U2', 'U1']);
});

it('falls back to the stored transcript when the driver has no history', function (): void {
    bindConnection(new EmptyHistoryThreadDriver(['name' => 'custom']), 'custom');
    Converse::bot('demo')->connection('custom');
    $thread = new Thread('custom', 'C1', 'T1');
    app(ConversationStore::class)->queueUserMessage(Message::make($thread->withBot('demo'), 'Stored', new User('U1'), new DateTimeImmutable)->withId('M1'));

    $thread = $thread->withBot('demo');

    expect(collect($thread->messages())->map(fn (Message $message): string => $message->text())->all())->toBe(['Stored']);
});

it('resolves the driver for a stored message on a thread with no bot', function (): void {
    bindConnection(new EmptyHistoryThreadDriver(['name' => 'custom']), 'custom');
    $thread = new Thread('custom', 'C1', 'T1');
    app(ConversationStore::class)->storeBotMessage(new SentMessage($thread, 'M1'), 'Stored');

    $message = collect($thread->messages())->first();

    expect($message?->thread()->bot())->toBeNull()
        ->and($message?->thread()->platform())->toBe('custom');
});

it('surfaces a history failure instead of falling back to a partial transcript', function (): void {
    bindConnection(new FailingHistoryThreadDriver(['name' => 'custom']), 'custom');
    Converse::bot('demo')->connection('custom');
    $thread = new Thread('custom', 'C1', 'T1');
    app(ConversationStore::class)->queueUserMessage(Message::make($thread->withBot('demo'), 'Stored', new User('U1'), new DateTimeImmutable)->withId('M1'));

    $thread = $thread->withBot('demo');

    expect(fn (): array => iterator_to_array($thread->messages()))
        ->toThrow(RuntimeException::class, 'history unavailable');
});

it('reads driver history once when the messages are iterated more than once', function (): void {
    $driver = new HistoryThreadDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1');

    $messages = $thread->messages();

    expect(collect($messages)->map(fn (Message $message): string => $message->text())->all())->toBe(['anonymous', 'me too', 'again', 'hello', 'hi'])
        ->and(collect($messages)->map(fn (Message $message): string => $message->text())->all())->toBe(['anonymous', 'me too', 'again', 'hello', 'hi'])
        ->and($driver->reads)->toBe(1);
});

it('falls back to the plain user id when a driver has no mention syntax', function (): void {
    bindConnection(new ThreadDriver(['name' => 'custom']), 'custom');
    $thread = new Thread('custom', 'C1');

    expect($thread->mention(new User('U1'))->content())->toBe('U1')
        ->and($thread->mention('U2')->content())->toBe('U2');
});

it('isolates meta for bot-bound threads while preserving botless meta', function (): void {
    $thread = new Thread('custom', 'C1');
    $legacy = $thread;
    $support = $thread->withBot('support');
    $sales = $thread->withBot('sales');

    $legacy->putMeta('shared', true);
    $support->putMeta('owner', 'support');
    $sales->putMeta('owner', 'sales');

    expect($support->meta())->toBe(['shared' => true, 'owner' => 'support'])
        ->and($sales->meta())->toBe(['shared' => true, 'owner' => 'sales'])
        ->and($legacy->meta())->toBe(['shared' => true]);
});

it('reports whether the bot sent a message in the thread', function (): void {
    $fake = Converse::fake();
    Converse::bot('demo')->connection('fake');

    $thread = new Thread('fake', 'C1', 'T1', bot: 'demo');
    $sent = $thread->send('Working on it...');

    expect($thread->hasSent($sent->id()))->toBeTrue()
        ->and($thread->hasSent('never-sent'))->toBeFalse()
        ->and($fake->sent())->toHaveCount(1);
});

it('reports only bot messages that are live in the active thread or are its root', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $root = new Thread('fake', 'C1', bot: 'demo')->send('I opened this thread.');
    $thread = new Thread('fake', 'C1', $root->id(), bot: 'demo');
    $sibling = new Thread('fake', 'C1', 'T2', bot: 'demo')->send('Elsewhere.');
    $deleted = $thread->send('Gone soon.');
    $thread->delete($deleted->id());

    expect($thread->hasSent($root->id()))->toBeTrue()
        ->and($thread->hasSent($sibling->id()))->toBeFalse()
        ->and($thread->hasSent($deleted->id()))->toBeFalse()
        ->and(new Thread('fake', 'C1', bot: 'demo')->hasSent($sibling->id()))->toBeFalse();
});

it('forgets a root message the bot deletes from inside its thread', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $root = new Thread('fake', 'C1', bot: 'demo')->send('I opened this thread.');
    $thread = new Thread('fake', 'C1', $root->id(), bot: 'demo');

    $thread->delete($root->id());

    expect($thread->hasSent($root->id()))->toBeFalse();
});

it('reports whether the bot started the thread', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $root = new Thread('fake', 'C1', bot: 'demo');
    $sent = $root->send('I opened this thread.');

    expect(new Thread('fake', 'C1', $sent->id(), bot: 'demo')->wasStartedByBot())->toBeTrue()
        ->and(new Thread('fake', 'C1', 'someone-else', bot: 'demo')->wasStartedByBot())->toBeFalse()
        ->and($root->wasStartedByBot())->toBeFalse()
        ->and(new Thread('fake', 'C1', $sent->id())->wasStartedByBot())->toBeFalse();
});

it('resolves user info through the driver and falls back to null', function (): void {
    Converse::fake()->withUsers(new User('U1', 'Nuno'));
    Converse::bot('demo')->connection('fake');

    $thread = new Thread('fake', 'C1', 'T1', bot: 'demo');

    expect($thread->getUser('U1')?->name())->toBe('Nuno')
        ->and($thread->getUser(new User('U1'))?->name())->toBe('Nuno')
        ->and($thread->getUser('U404'))->toBeNull()
        ->and($thread->getUser(''))->toBeNull();
});

it('lists only stored attachments from the thread transcript', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $thread = new Thread('fake', 'C1', 'T1', bot: 'demo');

    expect($thread->attachments())->toBeEmpty()
        ->and($thread->attachments(5))->toBeEmpty();
});

it('round-trips an address through encode and decode', function (): void {
    $thread = new Thread('slack', 'team:general/чат', 'ветка');
    $decoded = Thread::decode($thread->encode());

    expect($decoded)->toEqual($thread)
        ->and((string) $thread)->toBe($thread->encode())
        ->and($thread->toArray())->toBe([
            'connection' => 'slack',
            'channel' => 'team:general/чат',
            'id' => 'ветка',
            'user' => null,
            'direct_message' => false,
            'bot' => null,
        ])
        ->and(json_decode(json_encode($thread, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($thread->toArray());
});

it('round-trips a channel-level address, keeping the empty thread segment', function (): void {
    $channel = new Thread('telegram', 'CH1');

    expect($channel->encode())->toBe('telegram:CH1:')
        ->and(Thread::decode($channel->encode()))->toEqual($channel)
        ->and($channel->id())->toBeNull()
        ->and($channel->toArray())->toBe([
            'connection' => 'telegram',
            'channel' => 'CH1',
            'id' => null,
            'user' => null,
            'direct_message' => false,
            'bot' => null,
        ]);
});

it('rejects a malformed encoded address', function (): void {
    Thread::decode('not-a-key');
})->throws(InvalidIdentifierException::class, 'Invalid thread ID [not-a-key].');

it('exposes the database form of an address', function (): void {
    $channel = new Thread('slack', 'team:general');

    expect($channel->externalId())->toBe('team%3Ageneral')
        ->and($channel->externalIdPrefix())->toBe('team%3Ageneral:')
        ->and($channel->withId('th:read')->externalId())->toBe('team%3Ageneral:th%3Aread')
        ->and(Thread::fromExternalId('slack', 'team%3Ageneral:th%3Aread'))
        ->toEqual(new Thread('slack', 'team:general', 'th:read'));
});

it('round trips GitHub addresses through the database form', function (): void {
    $thread = new Thread('github', 'laravel/converse', '2:review:7');

    expect($thread->externalId())->toBe('laravel%2Fconverse:2%3Areview%3A7')
        ->and(Thread::fromExternalId('github', $thread->externalId()))->toEqual($thread)
        ->and(Thread::decode($thread->encode()))->toEqual($thread);
});

it('narrows to a channel and widens back into a thread', function (): void {
    $thread = new Thread('slack', 'C1', 'T1', new User('U1'), bot: 'demo');

    expect($thread->forChannel()->id())->toBeNull()
        ->and($thread->forChannel()->channel()->id())->toBe('C1')
        ->and($thread->forChannel()->bot())->toBe('demo')
        ->and($thread->forChannel()->user()?->id())->toBe('U1')
        ->and($thread->withId('T2')->id())->toBe('T2')
        ->and($thread->id())->toBe('T1');
});

it('rebinds an address to another bot and actor', function (): void {
    $thread = new Thread('slack', 'C1', 'T1', new User('U1'), bot: 'demo');
    $rebound = $thread->withBot('support')->withUser(new User('U2'))->withDirectMessage();

    expect($rebound->bot())->toBe('support')
        ->and($rebound->user()?->id())->toBe('U2')
        ->and($rebound->isDirectMessage())->toBeTrue()
        ->and($rebound->encode())->toBe($thread->encode())
        ->and($thread->bot())->toBe('demo');
});

it('sends an ephemeral message to an explicit recipient', function (): void {
    $driver = new NativeEphemeralThreadDriver(['name' => 'slack']);
    bindConnection($driver, 'slack');

    new Thread('slack', 'C1')->sendEphemeral('Private', 'U9');
    new Thread('slack', 'C1')->sendEphemeral('Private', new User('U8'));

    expect($driver->ephemeral)->toHaveCount(2)
        ->and($driver->ephemeral[0]['to']->id())->toBe('U9')
        ->and($driver->ephemeral[1]['to']->id())->toBe('U8');
});

interface SupportsPolls extends Laravel\Converse\Contracts\Drivers\Driver {}

class PollAction extends Action
{
    public function handle(Thread $thread): void
    {
        $this->driverFor($thread, SupportsPolls::class);
    }
}

class ThreadDriver extends Driver
{
    /** @var array<int, array{thread: Thread, content: Card|Markdown|string}> */
    public array $sent = [];

    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $this->sent[] = ['thread' => $thread, 'content' => $content];

        return new SentMessage($thread, 'sent-'.count($this->sent));
    }
}

class DirectMessageThreadDriver extends ThreadDriver implements SupportsOpenDirectMessages
{
    /** @var array<int, string> */
    public array $opened = [];

    public function openDirectMessage(string $recipient): Thread
    {
        $this->opened[] = $recipient;

        return new Thread('driver-connection', 'direct-'.$recipient);
    }
}

class NativeEphemeralThreadDriver extends DirectMessageThreadDriver implements SupportsSendEphemeralMessages
{
    /** @var array<int, array{thread: Thread, content: Card|Markdown|string, to: User}> */
    public array $ephemeral = [];

    public function sendEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        $this->ephemeral[] = ['thread' => $thread, 'content' => $content, 'to' => $to];

        return new SentMessage($thread, 'ephemeral-'.count($this->ephemeral));
    }
}

class HistoryThreadDriver extends ThreadDriver implements SupportsListMessages
{
    public int $reads = 0;

    /** @return iterable<int, Message> */
    public function listMessages(Thread $thread, ?int $limit = null, ?string $before = null): iterable
    {
        $this->reads++;

        yield Message::make($thread, 'anonymous', User::anonymous(), new DateTimeImmutable);
        yield Message::make($thread, 'me too', new User('U2'), new DateTimeImmutable);
        yield Message::make($thread, 'again', new User('U1'), new DateTimeImmutable);
        yield Message::make($thread, 'hello', new User('bot', isBot: true), new DateTimeImmutable);
        yield Message::make($thread, 'hi', new User('U1'), new DateTimeImmutable);
    }
}

class MutableThreadDriver extends ThreadDriver implements SupportsAddReactions, SupportsDeleteMessages, SupportsRemoveReactions
{
    /** @var array<int, array{Thread, string}> */
    public array $deleted = [];

    /** @var array<int, array{Thread, string, Emoji|string}> */
    public array $removedReactions = [];

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->deleted[] = [$thread, $messageId];
    }

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void {}

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->removedReactions[] = [$thread, $messageId, $emoji];
    }
}

class EmptyHistoryThreadDriver extends ThreadDriver implements SupportsListMessages
{
    /** @return iterable<int, Message> */
    public function listMessages(Thread $thread, ?int $limit = null, ?string $before = null): iterable
    {
        return [];
    }
}

class FailingHistoryThreadDriver extends ThreadDriver implements SupportsListMessages
{
    /** @return iterable<int, Message> */
    public function listMessages(Thread $thread, ?int $limit = null, ?string $before = null): iterable
    {
        yield Message::make($thread, 'partial', new User('U1'), new DateTimeImmutable);

        throw new RuntimeException('history unavailable');
    }
}
