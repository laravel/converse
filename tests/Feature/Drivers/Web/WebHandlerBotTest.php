<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
});

function sendToHandler(string $bot = 'helper'): TestResponse
{
    return test()->postJson("/converse/{$bot}/web", ['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]]);
}

it('claims no run when nothing on a handler bot answers the message', function (): void {
    Converse::bot('helper', ReactionHandler::class)->connection('web');

    sendToHandler()
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Nothing on this bot answers that message.'])
        ->assertHeader('Cache-Control', 'no-store, private');

    expect(Run::query()->count())->toBe(0);
});

it('leaves handler bots that do answer for the next step', function (string $handler): void {
    Converse::bot('helper', $handler)->connection('web');

    sendToHandler()->assertNotFound();

    expect(Run::query()->count())->toBe(0);
})->with([DirectMessageHandler::class, FallbackHandler::class]);
