<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;

beforeEach(function (): void {
    config()->set('converse.connections.teams.client_id', 'app-id');
    config()->set('converse.connections.teams.client_secret', 'secret');
    config()->set('converse.connections.teams.tenant_id', 'tenant-1');
    config()->set('converse.callbacks.signing_secret', 'callback-secret');

    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'bot-token', 'expires_in' => 3600]),
        'smba.trafficmanager.net/*' => Http::response(['id' => 'reply-1']),
    ]);
});

/**
 * @return array<int, array<string, mixed>>
 */
function teamsActivities(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), 'smba.trafficmanager.net'))
        ->map(fn (Request $request): array => ['method' => $request->method(), 'url' => $request->url(), ...$request->data()])
        ->values()
        ->all();
}

it('answers a channel mention in its reply chain', function (): void {
    SupportAgent::fake(['Three tasks are due.']);

    Converse::agent('support', SupportAgent::class)->connection('teams');

    HandleInboundEvent::dispatchSync('support', 'teams', payload('teams/channel_mention'));

    $replies = collect(teamsActivities())->where('type', 'message')->values();

    expect(collect(teamsActivities())->where('type', 'typing'))->not->toBeEmpty()
        ->and($replies)->toHaveCount(1)
        ->and($replies[0]['url'])->toBe('https://smba.trafficmanager.net/amer/v3/conversations/19%3Ageneral%40thread.tacv2%3Bmessageid%3D1699999999999/activities')
        ->and($replies[0]['text'])->toBe('Three tasks are due.');
});

it('pauses for an approval card and resumes when the button is clicked', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('teams');

    HandleInboundEvent::dispatchSync('support', 'teams', payload('teams/personal_message'));

    $request = collect(teamsActivities())->firstWhere('attachments');
    $approve = collect($request['attachments'][0]['content']['body'])->firstWhere('type', 'ActionSet')['actions'][0];

    expect($approve['title'])->toBe('Approve')
        ->and($approve['style'])->toBe('positive');

    $click = payload('teams/card_action');
    $click['replyToId'] = 'reply-1';
    $click['value'] = $approve['data'];

    HandleInboundEvent::dispatchSync('support', 'teams', $click);

    $activities = collect(teamsActivities());

    expect($activities->where('method', 'PUT')->first()['url'])->toEndWith('/activities/reply-1')
        ->and($activities->where('type', 'message')->pluck('text')->filter()->values()->all())->toContain('Deployment deleted.');
});
