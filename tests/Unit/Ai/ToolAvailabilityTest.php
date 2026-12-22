<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\AddReaction;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DownloadAttachment;
use Laravel\Converse\Ai\Tools\EditCard;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendCard;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Ai\Tools\Unsubscribe;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Ai\Tools\WhatsApp\SendContact;
use Laravel\Converse\Ai\Tools\WhatsApp\SendLocation;
use Laravel\Converse\Ai\Tools\WhatsApp\SendSticker;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Tests\Fixtures\ReactingDriver;
use Laravel\Converse\Tests\Fixtures\UnregisteredTool;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

function toolNamesOn(string $connection, Closure $toolset, bool $directMessage = false, ?User $user = null): array
{
    $thread = new Thread($connection, 'C1', 'T1', $user, directMessage: $directMessage);

    $tools = app(ThreadContext::class)->for($thread, $toolset);

    return $tools->map(fn (object $tool): string => $tool::class)->all();
}

it('leaves out the default tools a driver cannot run', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::default(), user: new User('U1')))->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        Subscribe::class,
        Unsubscribe::class,
    ]);
});

it('keeps the reaction tools where the driver can react', function (): void {
    bindConnection(new ReactingDriver(['name' => 'reacting']), 'reacting');

    expect(toolNamesOn('reacting', fn (): Toolset => Toolset::default()))
        ->toContain(AddReaction::class, RemoveReaction::class)
        ->not->toContain(DownloadAttachment::class);
});

it('leaves out the write tools a driver cannot run', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::everything()->messaging()))->toBe([SendMessage::class])
        ->and(toolNamesOn('bare', fn (): Toolset => Toolset::everything()->cards()))->toBe([SendCard::class])
        ->and(toolNamesOn('bare', fn (): Toolset => Toolset::everything()))->not->toContain(
            EditMessage::class,
            DeleteMessage::class,
            UpdateStatus::class,
            EditCard::class,
        );
});

it('leaves out the tools a direct message has no use for', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::default(), directMessage: true, user: new User('U1')))->toBe([
        ListMessages::class,
        GetUser::class,
    ]);
});

it('registers the user lookup only where it can name someone', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::default(), directMessage: true))->not->toContain(GetUser::class)
        ->and(toolNamesOn('bare', fn (): Toolset => Toolset::default(), directMessage: true, user: User::anonymous()))->not->toContain(GetUser::class)
        ->and(toolNamesOn('bare', fn (): Toolset => Toolset::default(), directMessage: true, user: new User('U1')))->toContain(GetUser::class)
        ->and(toolNamesOn('bare', fn (): Toolset => Toolset::default(), user: User::anonymous()))->toContain(GetUser::class);

    Converse::fake();

    expect(toolNamesOn('fake', fn (): Toolset => Toolset::default(), directMessage: true))->toContain(GetUser::class);
});

it('registers the default tools each built-in driver can use', function (string $connection, bool $directMessage, ?User $user, array $expected): void {
    expect(toolNamesOn($connection, fn (): Toolset => Toolset::default(), $directMessage, $user))->toBe($expected);
})->with([
    'slack channel' => ['slack', false, new User('U1'), [ListMessages::class, ListUsers::class, GetUser::class, GetChannel::class, DownloadAttachment::class, AddReaction::class, RemoveReaction::class, Subscribe::class, Unsubscribe::class]],
    'slack direct message' => ['slack', true, new User('U1'), [ListMessages::class, GetUser::class, DownloadAttachment::class, AddReaction::class, RemoveReaction::class]],
    'telegram group' => ['telegram', false, new User('U1'), [ListMessages::class, ListUsers::class, GetUser::class, GetChannel::class, DownloadAttachment::class, AddReaction::class, RemoveReaction::class, Subscribe::class, Unsubscribe::class]],
    'scheduled telegram group' => ['telegram', false, User::anonymous(), [ListMessages::class, ListUsers::class, GetUser::class, GetChannel::class, DownloadAttachment::class, AddReaction::class, RemoveReaction::class, Subscribe::class, Unsubscribe::class]],
    'telegram private chat' => ['telegram', true, new User('U1'), [ListMessages::class, GetUser::class, DownloadAttachment::class, AddReaction::class, RemoveReaction::class]],
    'scheduled telegram private chat' => ['telegram', true, User::anonymous(), [ListMessages::class, DownloadAttachment::class, AddReaction::class, RemoveReaction::class]],
    'terminal' => ['terminal', true, new User('you'), [ListMessages::class, GetUser::class]],
    'web' => ['web', true, null, []],
]);

it('leaves out the message history where the driver supplies it to the agent', function (): void {
    expect(toolNamesOn('web', fn (): Toolset => Toolset::default(), directMessage: true))->toBeEmpty()
        ->and(toolNamesOn('web', fn (): Toolset => Toolset::everything()->threadContext(), directMessage: true))->not->toContain(ListMessages::class);
});

it('registers the ephemeral message tool only where the driver can send one', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([SendEphemeralMessage::class])))->toBeEmpty();

    Converse::fake();

    expect(toolNamesOn('fake', fn (): Toolset => Toolset::from([SendEphemeralMessage::class]), user: new User('U1')))->toBe([SendEphemeralMessage::class])
        ->and(toolNamesOn('fake', fn (): Toolset => Toolset::from([SendEphemeralMessage::class]), user: User::anonymous()))->toBeEmpty();
});

it('registers WhatsApp message tools only on WhatsApp connections', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');
    bindConnection(new BareReactingDriver(['name' => 'whatsapp', 'driver' => 'whatsapp']), 'whatsapp');

    $tools = [SendLocation::class, SendContact::class, SendSticker::class];

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from($tools)))->toBeEmpty()
        ->and(toolNamesOn('whatsapp', fn (): Toolset => Toolset::from($tools)))->toBe($tools);
});

it('hands the hook the thread by type and injects its other dependencies', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([BareConnectionTool::class])))->toBe([BareConnectionTool::class]);
});

it('registers a tool only when its hook returns true', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([TruthyHookTool::class])))->toBeEmpty();
});

it('leaves out a tool that does not register for the thread', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([UnregisteredTool::class, Subscribe::class])))->toBe([Subscribe::class]);
});

it('keeps a tool that registers for the thread', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([AvailableTool::class])))->toBe([AvailableTool::class]);
});

class AvailableTool extends UnregisteredTool
{
    public function shouldRegister(Thread $thread): bool
    {
        return true;
    }
}

class BareConnectionTool extends UnregisteredTool
{
    public function shouldRegister(Thread $current, ?Repository $config = null): bool
    {
        return $current->connection() === 'bare' && $config instanceof Repository;
    }
}

class TruthyHookTool implements Tool
{
    public function description(): string
    {
        return 'Returns a truthy string from its hook.';
    }

    public function shouldRegister(Thread $thread): string
    {
        return 'false';
    }

    public function handle(Request $request): string
    {
        return '';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
