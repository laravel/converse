<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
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
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

beforeEach(function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $this->withinConverse = fn (Closure $callback): mixed => $context->for($thread, $callback);
});

it('registers no tools outside a converse agent run', function (): void {
    expect(Converse::tools()->threadContext())->toBeEmpty()
        ->and(Converse::tools()->messaging())->toBeEmpty()
        ->and(Converse::tools())->toBeEmpty();
});

it('keeps the outer context active after a nested run', function (): void {
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function () use ($context, $thread): void {
        $context->for($thread, fn (): true => true);

        expect(Converse::tools()->threadContext())->not->toBeEmpty();
    });

    expect(Converse::tools()->threadContext())->toBeEmpty();
});

it('collects the read-only thread context tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->threadContext());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        DownloadAttachment::class,
    ]);
});

it('collects the messaging tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        SendMessage::class,
        EditMessage::class,
        DeleteMessage::class,
        UpdateStatus::class,
    ]);
});

it('collects the card tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->cards());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        SendCard::class,
        EditCard::class,
    ]);
});

it('keeps the card tools out of the default set', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Toolset::default());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->not->toContain(SendCard::class, EditCard::class);
});

it('collects the reaction tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->reactions());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        AddReaction::class,
        RemoveReaction::class,
    ]);
});

it('collects every platform agnostic tool and runs them without approval', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        DownloadAttachment::class,
        SendMessage::class,
        EditMessage::class,
        DeleteMessage::class,
        UpdateStatus::class,
        SendCard::class,
        EditCard::class,
        AddReaction::class,
        RemoveReaction::class,
        Subscribe::class,
        Unsubscribe::class,
    ]);

    foreach ($tools->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->toBeNull();
    }
});

it('may require approval on any write tool', function (): void {
    $tools = [
        new SendMessage()->requireApproval(),
        new DeleteMessage()->requireApproval(),
        new Subscribe()->requireApproval(),
        new SendEphemeralMessage()->requireApproval(),
    ];

    foreach ($tools as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('describes every tool and exposes its parameters', function (): void {
    $tools = [
        ...($this->withinConverse)(fn (): object => Converse::tools()),
        new SendEphemeralMessage,
        new SendLocation,
        new SendContact,
        new SendSticker,
    ];

    $parameters = [];

    foreach ($tools as $tool) {
        expect($tool->description())->not->toBeEmpty();

        $parameters[class_basename($tool)] = array_keys($tool->schema(new JsonSchemaTypeFactory));
    }

    expect($parameters)->toBe([
        'ListMessages' => ['limit', 'before_message_id', 'scope'],
        'ListUsers' => [],
        'GetUser' => ['user_id'],
        'GetChannel' => [],
        'DownloadAttachment' => ['attachment_id'],
        'SendMessage' => ['text'],
        'EditMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'UpdateStatus' => ['status'],
        'SendCard' => ['title', 'subtitle', 'fallback', 'elements', 'raw'],
        'EditCard' => ['message_id', 'title', 'subtitle', 'fallback', 'elements', 'raw'],
        'AddReaction' => ['message_id', 'emoji'],
        'RemoveReaction' => ['message_id', 'emoji'],
        'Subscribe' => [],
        'Unsubscribe' => [],
        'SendEphemeralMessage' => ['text'],
        'SendLocation' => ['latitude', 'longitude', 'name', 'address'],
        'SendContact' => ['formatted_name', 'first_name', 'last_name', 'phones'],
        'SendSticker' => ['link', 'id'],
    ]);
});

it('collects the subscription tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->subscriptions());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        Subscribe::class,
        Unsubscribe::class,
    ]);
});

it('drops the tools an agent excludes from a set', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging()->without(DeleteMessage::class, EditMessage::class));

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        SendMessage::class,
        UpdateStatus::class,
    ]);
});

it('requires approval on the named tools of a set', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging()->requireApproval(DeleteMessage::class));

    $approvals = $tools->whereInstanceOf(Approvable::class)->mapWithKeys(fn (object $tool): array => [
        class_basename($tool) => $tool->shouldRequestApproval(new Request) !== null,
    ])->all();

    expect($approvals)->toBe([
        'SendMessage' => false,
        'EditMessage' => false,
        'DeleteMessage' => true,
    ]);
});

it('requires approval on every approvable tool of a set when none are named', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging()->requireApproval());

    expect($tools)->toHaveCount(4);

    foreach ($tools->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('derives a new toolset instead of rewriting the tools it was given', function (): void {
    [$original, $approved] = ($this->withinConverse)(function (): array {
        $original = Converse::tools()->messaging();

        return [$original, $original->requireApproval()];
    });

    foreach ($original->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->toBeNull();
    }

    foreach ($approved->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});
