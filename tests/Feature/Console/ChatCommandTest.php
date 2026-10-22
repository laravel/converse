<?php

declare(strict_types=1);

use Illuminate\Console\Signals;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Console\ChatCommand;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;

class TerminalBot implements HandlesActions, HandlesCommands, HandlesMessages
{
    /** @var array<int, string|null> */
    public static array $threads = [];

    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Ran {$command->name()} with [{$command->text()}].");
    }

    public function handleMessage(Message $message): void
    {
        static::$threads[] = $message->thread()->id();

        if ($message->text() === 'card') {
            $message->thread()->send(Card::make('Approval required')->add(Actions::make(
                Button::make('approve')->withLabel('Approve')->withValue('yes'),
                LinkButton::make('Docs', 'https://laravel.com/docs'),
            )));

            return;
        }

        if ($message->text() === 'slow') {
            posix_kill(getmypid(), SIGINT);

            $message->thread()->send('Too late.');

            return;
        }

        if ($message->text() === 'boom') {
            throw new RuntimeException('The handler exploded.');
        }

        if ($message->text() === 'unauthorized') {
            Http::post('https://api.openai.com/v1/responses')->throw();
        }

        $message->thread()->send('You said: '.$message->text());
    }

    public function handleAction(Action $action): void
    {
        $action->thread()->send("Handled {$action->actionId()} with {$action->value()}.");
    }
}

beforeEach(function (): void {
    TerminalBot::$threads = [];

    Converse::bot('support', TerminalBot::class)->connection('slack');
});

it('sends what the user types to the bot and prints the reply', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('may be run through the agent:chat alias', function (): void {
    $this->artisan('agent:chat support')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('starts a fresh thread every time the command runs', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'Hello')
        ->expectsQuestion('You', 'Again')
        ->expectsQuestion('You', 'exit')
        ->assertSuccessful();

    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'Hello')
        ->expectsQuestion('You', 'exit')
        ->assertSuccessful();

    [$first, $again, $second] = TerminalBot::$threads;

    expect($first)->not->toBeNull()
        ->and($again)->toBe($first)
        ->and($second)->not->toBe($first);
});

it('refuses to open a conversation when nothing can be typed into it', function (): void {
    $this->artisan('converse:chat support --no-interaction')
        ->expectsOutputToContain('Pass a prompt to preview a single message')
        ->assertFailed();
});

it('dispatches the control the user picks from the last card', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'card')
        ->expectsQuestion('Choose an action', '0')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain(' 1  Approve')
        ->expectsOutputToContain('Handled approve with yes.')
        ->assertSuccessful();
});

it('keeps talking when no control is picked', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'card')
        ->expectsQuestion('Choose an action', '-1')
        ->expectsQuestion('You', 'exit')
        ->assertSuccessful();
});

it('prints the destination of a control that only opens a link', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'card')
        ->expectsQuestion('Choose an action', '1')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('That button opens https://laravel.com/docs.')
        ->assertSuccessful();
});

it('reports a failing turn without ending the conversation', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'boom')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('The handler exploded.')
        ->assertSuccessful();
});

it('hints at the missing api key when the provider rejects the request', function (): void {
    Http::fake(['api.openai.com/*' => Http::response(status: 401)]);

    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'unauthorized')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('[OPENAI_API_KEY]')
        ->assertSuccessful();
});

it('sends a slash command to the command handler', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', '/refund order 1042')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('Ran refund with [order 1042].')
        ->assertSuccessful();
});

it('sends what the user types to a bot that only handles mentions', function (): void {
    Converse::bot('mentions', MentionBot::class);

    $this->artisan('converse:chat mentions')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('Mentioned with: Hello there')
        ->assertSuccessful();
});

it('talks to the only registered bot when none is given', function (): void {
    $this->artisan('converse:chat')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('requires a bot when several are registered', function (): void {
    Converse::bot('sales', TerminalBot::class);

    $this->artisan('converse:chat')
        ->expectsOutputToContain('Pass the bot to talk to: [support, sales].')
        ->assertFailed();
});

it('fails when the bot is not registered', function (): void {
    $this->artisan('converse:chat unknown')
        ->expectsOutputToContain('Bot [unknown] is not registered.')
        ->assertFailed();
});

it('fails when the connection is not defined', function (): void {
    Converse::bot('sales', TerminalBot::class)->connection('slack');

    $this->artisan('converse:chat sales --connection=discord')
        ->expectsOutputToContain('Bot [sales] is not bound to the [discord] connection.')
        ->assertFailed();
});

it('talks to a bot that was never bound to a chat platform', function (): void {
    Converse::bot('local', TerminalBot::class);

    $this->artisan('converse:chat local')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('fails when the connection does not use the terminal driver', function (): void {
    Converse::bot('sales', TerminalBot::class)->connection('slack');

    $this->artisan('converse:chat sales --connection=slack')
        ->expectsOutputToContain('Connection [slack] does not use the [terminal] driver.')
        ->assertFailed();
});

it('opens with a header naming the bot, its kind, and its connections', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('handler · slack, terminal')
        ->assertSuccessful();
});

it('sends a single prompt, prints the reply, and leaves', function (): void {
    expect(Artisan::call('converse:chat', ['bot' => 'support', 'prompt' => 'Hello there']))->toBe(0)
        ->and(Artisan::output())
        ->toContain('support', 'handler · slack, terminal')
        ->toContain('Previewing a single message.')
        ->toContain('you', 'Hello there')
        ->toContain('You said: Hello there');
});

it('previews a card, controls and all, without waiting for a choice', function (): void {
    expect(Artisan::call('converse:chat', ['bot' => 'support', 'prompt' => 'card']))->toBe(0)
        ->and(Artisan::output())->toContain('Approval required', ' 1  Approve', ' 2  Docs');
});

it('names an agent bot as an agent in the header', function (): void {
    Converse::agent('concierge', fn (): TerminalBot => new TerminalBot);

    expect(Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Hello']))->toBe(0)
        ->and(Artisan::output())->toContain('agent · terminal');
});

it('shows each tool the agent calls with its arguments and result', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([
        new ToolCall('call-1', 'LookupOrder', ['order' => '1234']),
        'Your order shipped.',
    ]);

    expect(Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where is my order?']))->toBe(0)
        ->and(Artisan::output())
        ->toContain('LookupOrder(order: "1234")', 'Order 1234 shipped on Monday.')
        ->toContain('Your order shipped.');
});

it('shows a failing tool call with its error', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([
        new ToolCall('call-1', 'LookupOrder', ['order' => 'missing']),
        'I could not find it.',
    ]);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where is my order?']);

    expect(Artisan::output())->toContain('LookupOrder(order: "missing")', 'Order [missing] does not exist.');
});

it('pretty prints a json tool result', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new ToolCall('call-1', 'LookupOrder', ['order' => 'json']), 'Done.']);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where is my order?']);

    expect(Artisan::output())->toContain('⎿ {', '"status": "shipped",', '"sku": "A1",', '"quantity": 2');
});

it('shows structured arguments as json', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new ToolCall('call-1', 'LookupOrder', ['order' => '7', 'rush' => true, 'note' => null, 'items' => ['A1', 'B2']]), 'Done.']);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where is my order?']);

    expect(Artisan::output())->toContain('LookupOrder(order: "7", rush: true, note: null,', 'items: ["A1","B2"])');
});

it('cuts a long tool result short', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new ToolCall('call-1', 'LookupOrder', ['order' => 'long']), 'Done.']);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where is my order?']);

    expect(Artisan::output())->toContain('⎿ 1', '… +12 lines')->not->toContain('20');
});

it('marks an empty tool result', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new ToolCall('call-1', 'LookupOrder', ['order' => '']), 'Done.']);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where is my order?']);

    expect(Artisan::output())->toContain('⎿ (empty)');
});

it('prints how many tokens the reply took', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new TextResponse('Hello.', new TextUsage(outputTokens: 42), new Meta)]);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Hi']);

    expect(Artisan::output())->toContain('42 tokens · ');
});

it('collapses tool calls to their call line', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new ToolCall('call-1', 'LookupOrder', ['order' => '1234']), 'Done.']);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where?', '--tools' => 'collapsed']);

    expect(Artisan::output())->toContain('LookupOrder(order: "1234")')->not->toContain('shipped on Monday');
});

it('hides tool calls', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new ToolCall('call-1', 'LookupOrder', ['order' => '1234']), 'Done.']);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Where?', '--tools' => 'hidden']);

    expect(Artisan::output())->toContain('Done.')->not->toContain('LookupOrder(');
});

it('rejects an unknown display mode', function (): void {
    $this->artisan('converse:chat support --tools=loud')
        ->expectsOutputToContain('accept [full], [collapsed], or [hidden]')
        ->assertFailed();
});

it('rejects a context window that is not a positive number', function (): void {
    $this->artisan('converse:chat support --context=lots')
        ->expectsOutputToContain('must be a positive number of tokens')
        ->assertFailed();
});

it('shows how much of the context window a reply used', function (): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new TextResponse('Hello.', new TextUsage(inputTokens: 158, outputTokens: 42), new Meta)]);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Hi', '--context' => '1000']);

    expect(Artisan::output())->toContain('42 tokens · ', ' · 20% of context');
});

it('shows reasoning collapsed, in full, or not at all', function (string $display, array $shown, array $missing): void {
    Converse::agent('concierge', OrderAgent::class);

    OrderAgent::fake([new AgentResponse('run-1', 'Hello.', new TextUsage, new Meta)->withReasoning('The user greeted me warmly.')]);

    Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Hi', '--reasoning' => $display]);

    expect(Artisan::output())->toContain('Hello.', ...$shown)->not->toContain(...$missing);
})->with([
    'collapsed' => ['collapsed', ['∴ Thought · 5 words'], ['greeted me warmly']],
    'full' => ['full', ['∴ Thought · 5 words', 'The user greeted me warmly.'], ['∴ Thought · 1']],
    'hidden' => ['hidden', [], ['∴ Thought']],
]);

it('resumes an earlier conversation and replays it', function (): void {
    $this->artisan('converse:chat support --thread=t-1')
        ->expectsQuestion('You', 'Remember me')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('Resume this conversation with --thread=t-1')
        ->assertSuccessful();

    $this->artisan('converse:chat support --thread=t-1')
        ->expectsOutputToContain('You said: Remember me')
        ->expectsQuestion('You', 'exit')
        ->assertSuccessful();

    expect(TerminalBot::$threads)->toBe(['t-1']);
});

it('answers the built-in commands without bothering the bot', function (): void {
    $this->artisan('converse:chat support --thread=t-1')
        ->expectsQuestion('You', '/help')
        ->expectsOutputToContain('Show only the tool call')
        ->expectsQuestion('You', '/clear')
        ->expectsQuestion('You', '/id')
        ->expectsOutputToContain('Resume this conversation with --thread=t-1')
        ->expectsQuestion('You', '/tools collapsed')
        ->expectsOutputToContain('Showing tools collapsed.')
        ->expectsQuestion('You', '/reasoning loud')
        ->expectsOutputToContain('Choose /reasoning full, collapsed, or hidden.')
        ->expectsQuestion('You', '/exit')
        ->assertSuccessful();

    expect(TerminalBot::$threads)->toBeEmpty();
});

it('starts a new conversation on /new', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'Hello')
        ->expectsQuestion('You', '/new')
        ->expectsOutputToContain('Started a new conversation.')
        ->expectsQuestion('You', 'Again')
        ->expectsQuestion('You', 'exit')
        ->assertSuccessful();

    expect(TerminalBot::$threads)->toHaveCount(2)
        ->and(TerminalBot::$threads[0])->not->toBe(TerminalBot::$threads[1]);
});

it('sends a doubled slash to the bot as its own command', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', '//help me')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('Ran help with [me].')
        ->assertSuccessful();
});

it('stops a reply on ctrl+c and keeps talking', function (): void {
    Signals::resolveAvailabilityUsing(fn (): bool => true);

    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'slow')
        ->expectsOutputToContain('Stopped.')
        ->expectsQuestion('You', 'Hello')
        ->expectsOutputToContain('You said: Hello')
        ->expectsQuestion('You', 'exit')
        ->doesntExpectOutputToContain('Too late.')
        ->assertSuccessful();
});

it('does not retry a stopped reply', function (): void {
    Signals::resolveAvailabilityUsing(fn (): bool => true);

    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'slow')
        ->expectsQuestion('You', 'slow')
        ->expectsQuestion('You', 'slow')
        ->expectsQuestion('You', 'exit')
        ->doesntExpectOutputToContain('Something went wrong')
        ->assertSuccessful();
});

it('leaves when escape is pressed at the prompt', function (): void {
    Prompt::fake(['h', 'i', Key::ESCAPE]);
    (fn (): bool => static::$shouldFallback = false)->bindTo(null, Prompt::class)();

    $command = new class extends ChatCommand
    {
        public function typed(): ?string
        {
            return $this->read();
        }
    };

    expect($command->typed())->toBeNull();
});

it('completes commands and earlier messages as you type', function (array $keys, string $expected): void {
    Prompt::fake($keys);
    (fn (): bool => static::$shouldFallback = false)->bindTo(null, Prompt::class)();

    $command = new class extends ChatCommand
    {
        public function typed(): ?string
        {
            $this->history = ['hello world', 'how are you'];

            return $this->read();
        }
    };

    expect($command->typed())->toBe($expected);
})->with([
    'a command' => [['/', 't', Key::TAB, Key::ENTER], '/tools full'],
    'the latest matching message' => [['h', Key::TAB, Key::ENTER], 'how are you'],
    'nothing until something is typed' => [[Key::TAB, 'h', 'i', Key::ENTER], 'hi'],
]);

it('reads what is typed at the prompt', function (): void {
    Prompt::fake(['h', 'i', Key::ENTER]);
    (fn (): bool => static::$shouldFallback = false)->bindTo(null, Prompt::class)();

    $command = new class extends ChatCommand
    {
        public function typed(): ?string
        {
            return $this->read();
        }
    };

    expect($command->typed())->toBe('hi');
});

class OrderAgent implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'Track orders.';
    }

    public function tools(): iterable
    {
        return [new LookupOrder];
    }
}

class LookupOrder implements Tool
{
    public function description(): string
    {
        return 'Look up an order.';
    }

    public function handle(Request $request): string
    {
        throw_if($request['order'] === 'missing', RuntimeException::class, 'Order [missing] does not exist.');

        return match ($request['order']) {
            'json' => (string) json_encode(['status' => 'shipped', 'items' => [['sku' => 'A1', 'quantity' => 2]]]),
            'long' => implode("\n", range(1, 20)),
            '' => '',
            default => "Order {$request['order']} shipped on Monday.",
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return ['order' => $schema->string()->required()];
    }
}

class MentionBot implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Mentioned with: '.$message->text());
    }
}
