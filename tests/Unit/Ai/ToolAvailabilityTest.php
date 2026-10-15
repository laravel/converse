<?php

declare(strict_types=1);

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
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Contracts\Offerable;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Tests\Fixtures\PrivateThreadDriver;
use Laravel\Converse\Tests\Fixtures\ReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

function toolNamesOn(string $connection, Closure $toolset): array
{
    $thread = new Thread($connection, 'C1', 'T1');

    $tools = app(ThreadContext::class)->for($thread, $toolset);

    return $tools->map(fn (object $tool): string => $tool::class)->all();
}

it('leaves out the default tools a driver cannot run', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::default()))->toBe([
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

it('leaves out the tools a private thread has no use for', function (): void {
    bindConnection(new PrivateThreadDriver(['name' => 'private']), 'private');

    expect(toolNamesOn('private', fn (): Toolset => Toolset::default()))->toBe([GetUser::class]);
});

it('offers the ephemeral message tool only where the driver can send one', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([SendEphemeralMessage::class])))->toBeEmpty();

    Converse::fake();

    expect(toolNamesOn('fake', fn (): Toolset => Toolset::from([SendEphemeralMessage::class])))->toBe([SendEphemeralMessage::class]);
});

it('leaves out a tool that declares itself unavailable', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([UnavailableTool::class, Subscribe::class])))->toBe([Subscribe::class]);
});

it('keeps a tool that declares itself available', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    expect(toolNamesOn('bare', fn (): Toolset => Toolset::from([AvailableTool::class])))->toBe([AvailableTool::class]);
});

class UnavailableTool implements Offerable, Tool
{
    public function description(): string
    {
        return 'Never offered.';
    }

    public function isOfferedTo(Thread $thread): bool
    {
        return false;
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

class AvailableTool extends UnavailableTool
{
    public function isOfferedTo(Thread $thread): bool
    {
        return true;
    }
}
