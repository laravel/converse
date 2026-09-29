<?php

declare(strict_types=1);

use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class SupportBot implements HandlesActions, HandlesCommands, HandlesFallback, HandlesMentions, HandlesReactions
{
    /** @var array<int, string> */
    public static array $handled = [];

    public function handleMention(Message $message): void
    {
        static::$handled[] = 'mention:'.$message->thread()->channel()->id();
    }

    public function handleCommand(Command $command): void
    {
        static::$handled[] = 'command:'.$command->command();
    }

    public function handleAction(Action $action): void
    {
        static::$handled[] = 'action:'.$action->actionId();
    }

    public function handleReaction(Reaction $reaction): void
    {
        static::$handled[] = 'reaction:'.$reaction->emoji();
    }

    public function handleFallback(BotEvent $event): void
    {
        static::$handled[] = 'fallback:'.$event::class;
    }
}

class BotAwareHandler implements HandlesMentions
{
    public static ?string $seen = null;

    public function __construct(protected Bot $bot) {}

    public function handleMention(Message $message): void
    {
        static::$seen = $this->bot->name();
    }
}

class ActionHandler implements HandlesActions
{
    public function handleAction(Action $action): void
    {
        SupportBot::$handled[] = 'separate-action:'.$action->actionId();
    }
}

function botMessage(array $overrides = []): Message
{
    return new Message(
        thread: new Thread('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
        isMention: $overrides['isMention'] ?? false,
    );
}

beforeEach(function (): void {
    Converse::fake();

    SupportBot::$handled = [];

    Converse::bot('support', SupportBot::class)->connection('telegram')->debounce(1);
});

it('configures the bot fluently when defining it', function (): void {
    expect(Converse::bot('support')->debounceSeconds())->toBe(1);
});

it('allows fluent configuration to override the debounce', function (): void {
    expect(Converse::bot('support')->debounce(0)->debounceSeconds())->toBe(0);
});

it('requires a non-negative debounce', function (): void {
    Converse::bot('invalid', BotAwareHandler::class)->debounce(-1);
})->throws(InvalidBotException::class, 'Debounce [-1] must be a non-negative integer');

it('rejects a different handler for an existing bot', function (): void {
    Converse::bot('support', BotAwareHandler::class);
})->throws(InvalidBotException::class, 'already been registered with a different handler');

it('composes handlers that own different routing slots', function (): void {
    Converse::bot('composed', BotAwareHandler::class, ActionHandler::class)->connection('telegram');

    Converse::incoming('composed', new Action(new Thread('telegram', 'C1', 'T1'), 'approve', new User('U1')));

    expect(SupportBot::$handled)->toBe(['separate-action:approve']);
});

it('rejects handlers that own the same routing slot', function (): void {
    Converse::bot('duplicate', SupportBot::class, BotAwareHandler::class);
})->throws(InvalidBotException::class, 'multiple handlers for routing slot [mention]');

it('routes each event to the contract method the handler implements', function (): void {
    Converse::incoming('support', botMessage(['isMention' => true]));
    Converse::incoming('support', new Command(new Thread('telegram', 'C1', 'T1'), 'status', new User('U1')));
    Converse::incoming('support', new Action(new Thread('telegram', 'C1', 'T1'), 'approve', new User('U1')));
    Converse::incoming('support', new Reaction(new Thread('telegram', 'C1', 'T1'), '👍', new User('U1')));

    expect(SupportBot::$handled)->toBe([
        'mention:C1',
        'command:status',
        'action:approve',
        'reaction:👍',
    ]);
});

it('routes any command to the catch-all rather than requiring registration by name', function (): void {
    Converse::incoming('support', new Command(new Thread('telegram', 'C1', 'T1'), 'anything', new User('U1')));

    expect(SupportBot::$handled)->toBe(['command:anything']);
});

it('falls back for events the handler has no contract for', function (): void {
    Converse::incoming('support', botMessage());

    expect(SupportBot::$handled)->toBe(['fallback:'.Message::class]);
});

it('resolves the thread from an event that was never routed', function (): void {
    Converse::bot('lazy')->connection('telegram');

    $message = botMessage();

    expect($message->thread()->channel()->id())->toBe('C1');
});

it('injects the bot into a handler class constructor', function (): void {
    BotAwareHandler::$seen = null;

    Converse::bot('aware', BotAwareHandler::class)->connection('telegram');
    Converse::incoming('aware', botMessage(['isMention' => true]));

    expect(BotAwareHandler::$seen)->toBe('aware');
});
