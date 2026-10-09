<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\TraitMemoryAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];
    $this->converse = Converse::fake();
});

it('remembers the conversation as the thread and continues it mapped to the thread', function (): void {
    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());
    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'again',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBe(['conversation-one'])
        ->and(MemoryAgent::$participants[0])->toBeInstanceOf(AgentParticipant::class)
        ->and(MemoryAgent::$participants[0]->id)->toBe(ThreadModel::query()->sole()->getKey())
        ->and(MemoryAgent::$participants[1])->toEqual(MemoryAgent::$participants[0])
        ->and(app(ConversationStore::class)->agentConversation(new Thread('telegram', 'C1', 'T1')->withBot('support')))->toBe('conversation-one');
});

it('stores every remembered turn under the thread as its participant', function (): void {
    PersistentMemoryAgent::fake(['Remembered', 'Still here']);
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', PersistentMemoryAgent::class)->connection('telegram');

    foreach (['hello', 'again'] as $index => $text) {
        Converse::incoming('support', Message::make(
            $thread,
            $text,
            new User('U1'),
            new DateTimeImmutable,
        )->withDirectMessage()->withId('M'.$index));
    }

    $conversationId = app(ConversationStore::class)->agentConversation($thread->withBot('support'));
    $conversation = DB::table('agent_conversations')->sole();
    $threadId = ThreadModel::query()->sole()->getKey();

    expect($conversationId)->toBe($conversation->id)
        ->and($conversation->participant_type)->toBe(AgentParticipant::class)
        ->and($conversation->participant_id)->toBe($threadId)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(4)
        ->and(DB::table('agent_conversation_messages')->distinct()->pluck('participant_id')->all())->toBe([$threadId])
        ->and(DB::table('agent_conversation_messages')->distinct()->pluck('participant_type')->all())->toBe([AgentParticipant::class]);
});

it('persists conversations for agents that only use the RemembersConversations trait', function (): void {
    TraitMemoryAgent::fake(['Remembered', 'Still here']);
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', TraitMemoryAgent::class)->connection('telegram');

    foreach (['hello', 'again'] as $index => $text) {
        Converse::incoming('support', Message::make(
            $thread,
            $text,
            new User('U1'),
            new DateTimeImmutable,
        )->withDirectMessage()->withId('M'.$index));
    }

    $conversationId = app(ConversationStore::class)->agentConversation($thread->withBot('support'));

    expect(DB::table('agent_conversations')->sole()->id)->toBe($conversationId)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(4);
});

it('prompts remembered agents with plain message text and no history payload', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', MemoryAgent::class)
        ->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T2'),
        'This belongs to another topic.',
        new User('U3', name: 'Sam'),
        new DateTimeImmutable,
    )->withId('M0'));

    Converse::incoming('support', Message::make(
        $thread,
        'The deployment failed in production.',
        new User('U2', name: 'Taylor'),
        new DateTimeImmutable,
    )->withId('M1'));

    Converse::incoming('support', Message::make(
        $thread,
        '@support can you help?',
        new User('U1', name: 'Alex'),
        new DateTimeImmutable,
    )->withMention()->withId('M2'));

    Converse::incoming('support', Message::make(
        $thread,
        'It is still failing.',
        new User('U1', name: 'Alex'),
        new DateTimeImmutable,
    )->withId('M3'));

    expect(MemoryAgent::$prompts)->toHaveCount(2)
        ->and(MemoryAgent::$prompts[0])->toContain("<content>\n@support can you help?\n</content>")
        ->and(MemoryAgent::$prompts[1])->toContain("<content>\nIt is still failing.\n</content>")
        ->and(MemoryAgent::$continued)->toContain('conversation-one');
});

it('retains every user in the first queued memory turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $thread = new Thread('telegram', 'C1', 'T1');
    $bot = Converse::agent('support', MemoryAgent::class)->connection('telegram');
    $manager = app(ConcurrencyManager::class);

    $manager->dispatch($bot, Message::make(
        $thread,
        'First report',
        new User('U1', name: 'Alex'),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('M1'));
    $manager->dispatch($bot, Message::make(
        $thread,
        'Second report',
        new User('U2', name: 'Taylor'),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('M2'));

    new ProcessPendingMessages($thread->withBot('support'))->handle($manager);
    new ProcessPendingMessages($thread->withBot('support'), 1)->handle($manager);

    expect(MemoryAgent::$prompts[0])->toBe(<<<'TEXT'
    <message>
    message_id: M1
    <content>
    First report
    </content>
    </message>

    <message>
    message_id: M2
    <content>
    Second report
    </content>
    </message>
    TEXT);
});

it('resolves converse tools only while converse runs the agent', function (): void {
    expect(Converse::tools()->threadContext())->toBeEmpty();

    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    expect(MemoryAgent::$tools)->toBe([['ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'DownloadAttachment']])
        ->and(Converse::tools()->threadContext())->toBeEmpty();
});

it('resolves converse tools while constructing the agent', function (): void {
    $resolved = null;

    Converse::agent('support', function () use (&$resolved): MemoryAgent {
        $resolved = Converse::tools()->threadContext()->isNotEmpty();

        return new MemoryAgent;
    })->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    expect($resolved)->toBeTrue();
});

it('replays a remembered delivery instead of running the agent twice', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', MemoryAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make($thread, 'hello', new User('U1'), new DateTimeImmutable)->withDirectMessage()->withId('M1'));

    MessageModel::query()->where('role', 'user')->update(['status' => MessageStatus::Pending]);

    new ProcessPendingMessages($thread->withBot('support'))->handle(app(ConcurrencyManager::class));

    expect(MemoryAgent::$prompts)->toHaveCount(1)
        ->and(MemoryAgent::$prompts[0])->toContain("<content>\nhello\n</content>")
        ->and(MemoryAgent::$started)->toBe(1)
        ->and($this->converse->sent())->toHaveCount(2)
        ->and((string) $this->converse->sent()[1]['content'])->toBe('Remembered')
        ->and(app(ConversationStore::class)->meta($thread->withBot('support')))->not->toHaveKey('agent_delivery')
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});
