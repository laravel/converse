<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\EditCard;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('replaces a message this bot posted with a card', function (): void {
    $fake = Converse::fake();
    $thread = new Thread('fake', 'channel-1', 'thread-1');
    $sent = $thread->send('Working on it');

    $result = app(ThreadContext::class)->for($thread, fn (): string => new EditCard()->handle(new Request([
        'message_id' => $sent->id(),
        'title' => 'Done',
        'elements' => [['type' => 'text', 'text' => 'All finished.']],
    ])));

    expect($result)->toBe("Card [{$sent->id()}] edited.")
        ->and($fake->edited()[0]['thread'])->toEqual($thread)
        ->and($fake->edited()[0]['message_id'])->toBe($sent->id())
        ->and($fake->edited()[0]['content'])->toBeInstanceOf(Card::class)
        ->and($fake->edited()[0]['content']->title())->toBe('Done');
});

it('refuses to edit a message this bot did not post', function (): void {
    $fake = Converse::fake();
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $result = app(ThreadContext::class)->for($thread, fn (): string => new EditCard()->handle(new Request([
        'message_id' => 'message-1',
        'elements' => [['type' => 'text', 'text' => 'All finished.']],
    ])));

    expect($result)->toBe('That message was not posted by this bot, so it cannot be edited.')
        ->and($fake->edited())->toBeEmpty();
});

it('reports an invalid card instead of editing', function (): void {
    $fake = Converse::fake();
    $thread = new Thread('fake', 'channel-1', 'thread-1');
    $sent = $thread->send('Working on it');

    $result = app(ThreadContext::class)->for($thread, fn (): string => new EditCard()->handle(new Request([
        'message_id' => $sent->id(),
        'title' => '',
        'elements' => [['type' => 'image', 'url' => 'not-a-url']],
    ])));

    expect($result)->toBe('The card is invalid: A portable card image URL must be an absolute HTTP URL.')
        ->and($fake->edited())->toBeEmpty();
});

it('refuses to edit a message this bot posted in a sibling thread', function (): void {
    $fake = Converse::fake();
    $sibling = new Thread('fake', 'channel-1', 'thread-2')->send('Hello');
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $result = app(ThreadContext::class)->for($thread, fn (): string => new EditCard()->handle(new Request([
        'message_id' => $sibling->id(),
        'elements' => [['type' => 'text', 'text' => 'Hijacked.']],
    ])));

    expect($result)->toBe('That message was not posted by this bot, so it cannot be edited.')
        ->and($fake->edited())->toBeEmpty();
});
