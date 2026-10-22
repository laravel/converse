<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\DeliverActionCallback;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

class RoutingHandler implements HandlesActions, HandlesCommands, HandlesDirectMessages, HandlesMentions, HandlesMessages, HandlesReactions, HandlesSubscribedMessages
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleDirectMessage(Message $message): void
    {
        static::$handled[] = 'dm';
    }

    public function handleSubscribedMessage(Message $message): void
    {
        static::$handled[] = 'subscribed';
    }

    public function handleMention(Message $message): void
    {
        static::$handled[] = 'mention';
    }

    public function handleMessage(Message $message): void
    {
        static::$handled[] = 'message:'.$message->text();
    }

    public function handleAction(Action $action): void
    {
        static::$handled[] = 'action:'.$action->actionId();
    }

    public function handleReaction(Reaction $reaction): void
    {
        static::$handled[] = 'reaction:'.$reaction->emoji();
    }

    public function handleCommand(Command $command): void
    {
        static::$handled[] = 'command:'.$command->name();
    }
}

class FallbackRoutingHandler implements HandlesFallback
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleFallback(BotEvent $event): void
    {
        static::$handled[] = $event::class;
    }
}

class ActionFallbackRoutingHandler implements HandlesActions, HandlesFallback
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleAction(Action $action): void
    {
        static::$handled[] = 'action';
    }

    public function handleFallback(BotEvent $event): void
    {
        static::$handled[] = 'fallback';
    }
}

class MessageFallbackRoutingHandler implements HandlesFallback, HandlesMessages
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleFallback(BotEvent $event): void
    {
        static::$handled[] = 'fallback:'.$event::class;
    }

    public function handleMessage(Message $message): void
    {
        static::$handled[] = 'message';
    }
}

function message(array $overrides = []): Message
{
    return Message::make(
        thread: $overrides['thread'] ?? new Thread('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        user: $overrides['user'] ?? new User('U1'),
        sentAt: new DateTimeImmutable,
    )->withMention($overrides['isMention'] ?? false)->withDirectMessage($overrides['isDirectMessage'] ?? false);
}

beforeEach(function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
    Converse::fake();

    RoutingHandler::$handled = [];
    FallbackRoutingHandler::$handled = [];
    ActionFallbackRoutingHandler::$handled = [];
    MessageFallbackRoutingHandler::$handled = [];

    Converse::bot('support', RoutingHandler::class)
        ->connection('telegram');
});

it('routes direct messages ahead of everything else', function (): void {
    Converse::incoming('support', message(['isDirectMessage' => true, 'isMention' => true]));

    expect(RoutingHandler::$handled)->toBe(['dm']);
});

it('routes subscribed threads ahead of mentions', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');
    app(ConversationStore::class)->subscribe($thread->withBot('support'));

    Converse::incoming('support', message(['threadId' => $thread, 'isMention' => true]));

    expect(RoutingHandler::$handled)->toBe(['subscribed']);
});

it('routes agent approval action names for bots without agents', function (): void {
    Converse::incoming('support', new Action(
        new Thread('telegram', 'C1'),
        Approval::APPROVE_ACTION,
        new User('U1'),
    ));

    expect(RoutingHandler::$handled)->toBe(['action:'.Approval::APPROVE_ACTION]);
});

it('routes mentions ahead of general messages', function (): void {
    Converse::incoming('support', message(['isMention' => true]));

    expect(RoutingHandler::$handled)->toBe(['mention']);
});

it('routes general messages to the message handler', function (): void {
    Converse::incoming('support', message(['text' => 'deploy api']));

    expect(RoutingHandler::$handled)->toBe(['message:deploy api']);
});

it('routes event categories to their handler methods', function (): void {
    $thread = new Thread('telegram', 'C1');

    Converse::incoming('support', new Action($thread, 'approve-refund', new User('U1')));
    Converse::incoming('support', new Reaction($thread, 'thumbs_up', new User('U1')));
    Converse::incoming('support', new Command($thread, 'status', new User('U1')));

    expect(RoutingHandler::$handled)->toBe([
        'action:approve-refund',
        'reaction:thumbs_up',
        'command:status',
    ]);
});

it('routes events without a category handler to the fallback', function (): void {
    Converse::bot('fallback', FallbackRoutingHandler::class)
        ->connection('telegram');

    Converse::incoming('fallback', message());
    Converse::incoming('fallback', new Action(new Thread('telegram', 'C1'), 'unknown', new User('U1')));
    Converse::incoming('fallback', new Reaction(new Thread('telegram', 'C1'), 'wave', new User('U1')));
    Converse::incoming('fallback', new Command(new Thread('telegram', 'C1'), 'unknown', new User('U1')));

    expect(FallbackRoutingHandler::$handled)->toBe([
        Message::class,
        Action::class,
        Reaction::class,
        Command::class,
    ]);
});

it('prefers category handlers over the fallback handler', function (): void {
    Converse::bot('fallback', ActionFallbackRoutingHandler::class)
        ->connection('telegram');

    Converse::incoming('fallback', new Action(
        thread: new Thread('telegram', 'C1'),
        actionId: 'approve-refund',
        user: new User('U1'),
    ));

    expect(ActionFallbackRoutingHandler::$handled)->toBe(['action']);
});

it('never dispatches the bot own messages', function (): void {
    Converse::incoming('support', message([
        'isDirectMessage' => true,
        'user' => new User('B1', isBot: true, isSelf: true),
    ]));

    expect(RoutingHandler::$handled)->toBeEmpty();
});

it('never dispatches the bot own reactions', function (): void {
    Converse::incoming('support', new Reaction(
        thread: new Thread('telegram', 'C1', 'T1'),
        emoji: 'eyes',
        user: new User('B1', isBot: true, isSelf: true),
    ));

    expect(RoutingHandler::$handled)->toBeEmpty();
});

it('never dispatches the bot own deletions', function (): void {
    Converse::bot('message-fallback', MessageFallbackRoutingHandler::class)->connection('telegram');

    Converse::incoming('message-fallback', new MessageDeleted(
        new Thread('telegram', 'C1', 'T1'),
        '42',
        new User('B1', isBot: true, isSelf: true),
    ));

    expect(MessageFallbackRoutingHandler::$handled)->toBeEmpty();
});

it('dispatches reactions from other members', function (): void {
    Converse::incoming('support', new Reaction(
        thread: new Thread('telegram', 'C1', 'T1'),
        emoji: 'eyes',
        user: new User('U1'),
    ));

    expect(RoutingHandler::$handled)->toBe(['reaction:eyes']);
});

it('dispatches messages from other bots', function (): void {
    Converse::incoming('support', message([
        'isDirectMessage' => true,
        'user' => new User('B2', isBot: true),
    ]));

    expect(RoutingHandler::$handled)->toBe(['dm']);
});

it('does not run the fallback when the message handler handles the message', function (): void {
    Converse::bot('message-fallback', MessageFallbackRoutingHandler::class)->connection('telegram');

    Converse::incoming('message-fallback', message());

    expect(MessageFallbackRoutingHandler::$handled)->toBe(['message']);
});

it('routes lifecycle events without a dedicated handler to the fallback', function (): void {
    Converse::bot('message-fallback', MessageFallbackRoutingHandler::class)->connection('telegram');
    $updated = new MessageUpdated(message(['text' => 'updated']));
    $deleted = new MessageDeleted(new Thread('telegram', 'C1', 'T1'), '42', new User('U1'));

    Converse::incoming('message-fallback', $updated);
    Converse::incoming('message-fallback', $deleted);

    expect(MessageFallbackRoutingHandler::$handled)->toBe([
        'fallback:'.MessageUpdated::class,
        'fallback:'.MessageDeleted::class,
    ]);
});

it('never dispatches current bot message updates to the fallback', function (): void {
    Converse::bot('message-fallback', MessageFallbackRoutingHandler::class)->connection('telegram');
    $updated = new MessageUpdated(message([
        'user' => new User('B1', isBot: true, isSelf: true),
    ]));

    Converse::incoming('message-fallback', $updated);

    expect(MessageFallbackRoutingHandler::$handled)->toBeEmpty();
});

it('delivers a callback button to its endpoint instead of the bot handler', function (): void {
    Bus::fake([DeliverActionCallback::class]);
    $thread = new Thread('telegram', 'C1', 'T1');

    $card = app(ThreadContext::class)->for($thread, fn (): Card => app(CallbackRegistry::class)->prepare(
        Card::make('Deploy')->withChildren(Actions::make(
            Button::make('go')->withValue('1042')->withCallbackUrl('https://hooks.example.com/deploy'),
        )),
    ));

    Converse::incoming('support', new Action(
        thread: $thread,
        actionId: 'go',
        user: new User('U1'),
        value: $card->children()[0]->children()[0]->value(),
    ));

    Bus::assertDispatched(fn (DeliverActionCallback $job): bool => $job->url() === 'https://hooks.example.com/deploy' && $job->action()->value() === '1042');

    expect(RoutingHandler::$handled)->toBeEmpty();
});

it('routes a button without a callback url to the action handler', function (): void {
    Bus::fake([DeliverActionCallback::class]);

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: 'go',
        user: new User('U1'),
        value: '1042',
    ));

    Bus::assertNotDispatched(DeliverActionCallback::class);

    expect(RoutingHandler::$handled)->toBe(['action:go']);
});
