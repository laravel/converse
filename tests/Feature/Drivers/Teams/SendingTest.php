<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Teams\TeamsDriver;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.teams.client_id', 'app-id');
    config()->set('converse.connections.teams.client_secret', 'secret');
    config()->set('converse.connections.teams.tenant_id', 'tenant-1');

    $this->driver = Converse::connection('teams');
    $this->thread = new Thread('teams', '19:general@thread.tacv2', '1699999999999');
});

function fakeTeams(mixed $activities = null): void
{
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'bot-token', 'expires_in' => 3600]),
        'smba.trafficmanager.net/*' => $activities ?? Http::response(['id' => 'reply-1']),
    ]);
}

it('posts markdown into the reply chain with a cached client credentials token', function (): void {
    fakeTeams();

    $sent = $this->driver->sendMessage($this->thread, Markdown::make('**Done**'));
    $this->driver->sendMessage($this->thread, 'Again');

    expect($sent->id())->toBe('reply-1');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token'
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'app-id'
        && $request['scope'] === 'https://api.botframework.com/.default');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://smba.trafficmanager.net/teams/v3/conversations/19%3Ageneral%40thread.tacv2%3Bmessageid%3D1699999999999/activities'
        && $request->hasHeader('Authorization', 'Bearer bot-token')
        && $request['type'] === 'message'
        && $request['textFormat'] === 'markdown'
        && $request['text'] === '**Done**');

    Http::assertSent(fn ($request): bool => ($request->data()['text'] ?? null) === 'Again' && $request['textFormat'] === 'plain');

    expect(Http::recorded(fn ($request): bool => str_contains($request->url(), 'login.microsoftonline.com')))->toHaveCount(1);
});

it('uses the multi-tenant token endpoint without a tenant id', function (): void {
    fakeTeams();

    new TeamsDriver(['name' => 'teams', 'driver' => 'teams', 'client_id' => 'app-id', 'client_secret' => 'secret'])->sendMessage($this->thread, 'Hi');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://login.microsoftonline.com/botframework.com/oauth2/v2.0/token');
});

it('sends cards as Adaptive Card attachments', function (): void {
    fakeTeams();

    $this->driver->sendMessage($this->thread, Card::make('Refund')->add(Actions::make(Button::make('approve')->withLabel('Approve')->withValue('1042'))));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/activities')
        && $request['summary'] !== ''
        && $request['attachments'][0]['contentType'] === 'application/vnd.microsoft.card.adaptive'
        && $request['attachments'][0]['content']['body'][0]['text'] === 'Refund');
});

it('turns Teams mentions into mention entities', function (): void {
    fakeTeams();

    $mention = $this->driver->mention(new User('29:jane', name: 'Jane & Co'));

    $this->driver->sendMessage($this->thread, Markdown::make("Hi {$mention}"));

    expect((string) $mention)->toBe('<at id="29:jane">Jane &amp; Co</at>');

    Http::assertSent(fn ($request): bool => ($request->data()['text'] ?? null) === 'Hi <at>Jane &amp; Co</at>'
        && $request['entities'][0]['mentioned'] === ['id' => '29:jane', 'name' => 'Jane & Co']);
});

it('edits, deletes, and shows typing on the activity', function (): void {
    fakeTeams();

    $edited = $this->driver->editMessage($this->thread, 'reply-1', 'Updated');
    $this->driver->deleteMessage($this->thread, 'reply-1');
    $this->driver->updateStatus($this->thread, 'Thinking...');
    $this->driver->updateStatus($this->thread, ThreadStatus::Idle);

    expect($edited->id())->toBe('reply-1');

    Http::assertSent(fn ($request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/activities/reply-1') && $request['id'] === 'reply-1' && $request['text'] === 'Updated');
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/activities/reply-1'));
    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && ($request->data()['type'] ?? null) === 'typing');

    expect(Http::recorded(fn ($request): bool => ($request->data()['type'] ?? null) === 'typing'))->toHaveCount(1);
});

it('refreshes the token once when Teams rejects it', function (): void {
    fakeTeams(Http::sequence()->push(['error' => ['message' => 'expired']], 401)->push(['id' => 'reply-2']));

    expect($this->driver->sendMessage($this->thread, 'Hi')->id())->toBe('reply-2')
        ->and(Http::recorded(fn ($request): bool => str_contains($request->url(), 'login.microsoftonline.com')))->toHaveCount(2);
});

it('reports failed API calls and rate limits', function (): void {
    fakeTeams(Http::sequence()
        ->push(['error' => ['message' => 'Conversation not found']], 404)
        ->push([], 429, ['Retry-After' => '30']));

    expect(fn () => $this->driver->sendMessage($this->thread, 'Hi'))
        ->toThrow(DriverRequestException::class, 'Teams API call [POST v3/conversations/19%3Ageneral%40thread.tacv2%3Bmessageid%3D1699999999999/activities] failed with status [404] and error [Conversation not found].')
        ->and(fn () => $this->driver->sendMessage($this->thread, 'Hi'))->toThrow(function (RateLimitedException $exception): void {
            expect($exception->retryAfter())->toBe(30);
        });
});

it('reports a rejected or empty token response', function (): void {
    Http::fake(['login.microsoftonline.com/*' => Http::sequence()
        ->push(['error' => 'invalid_client'], 401)
        ->push(['token_type' => 'Bearer'])]);

    expect(fn () => $this->driver->sendMessage($this->thread, 'Hi'))
        ->toThrow(DriverRequestException::class, 'status [401] and error [invalid_client]')
        ->and(fn () => $this->driver->sendMessage($this->thread, 'Hi'))
        ->toThrow(DriverException::class, 'Microsoft Entra did not issue a Teams bot token.');
});
