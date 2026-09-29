<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Http::fake(fn ($request) => property_exists($this, 'slackResponder') && $this->slackResponder !== null
        ? ($this->slackResponder)($request)
        : Http::response(['ok' => true, 'ts' => '1700000000.000500']));

    MemoryAgent::$continued = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];

    Converse::agent('support', ApprovalAgent::class)->connection('slack');
});

it('does not fetch Slack history when running a remembered agent', function (): void {
    $this->slackResponder = function ($request) {
        if (str_contains($request->url(), 'auth.test')) {
            return Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']);
        }

        return Http::response(['ok' => true, 'ts' => '1700000000.000500']);
    };

    Converse::agent('history', MemoryAgent::class)->connection('slack');

    $payload = payload('slack/app_mention');
    $payload['event']['thread_ts'] = '1700000000.000000';
    $payload['event']['text'] = '<@UBOT> production';
    [$mention] = iterator_to_array(Converse::connection('slack')->events($payload));

    Converse::incoming('history', $mention);

    $payload['event_id'] = 'Ev0002';
    $payload['event']['ts'] = '1700000000.000200';
    $payload['event']['event_ts'] = '1700000000.000200';
    $payload['event']['text'] = '<@UBOT> it is still failing';
    [$followUp] = iterator_to_array(Converse::connection('slack')->events($payload));

    Converse::incoming('history', $followUp);

    expect(slackRequests('conversations.replies'))->toBeEmpty()
        ->and(MemoryAgent::$prompts)->toHaveCount(2)
        ->and(MemoryAgent::$prompts[0])->toContain("<content>\n<@UBOT> production\n</content>")
        ->and(MemoryAgent::$prompts[1])->toContain("<content>\n<@UBOT> it is still failing\n</content>")
        ->and(MemoryAgent::$continued)->toBe(['conversation-one']);
});

it('retries a failed reply delivery without replaying the AI turn', function (): void {
    $failed = false;

    $this->slackResponder = function ($request) use (&$failed) {
        if (str_contains($request->url(), 'conversations.replies')) {
            return Http::response(['ok' => true, 'messages' => []]);
        }

        if (str_contains($request->url(), 'chat.postMessage') && ! $failed) {
            $failed = true;

            throw new RuntimeException('Slack send failed.');
        }

        return Http::response(['ok' => true]);
    };

    Converse::agent('failing-send', MemoryAgent::class)->connection('slack');

    [$mention] = iterator_to_array(Converse::connection('slack')->events(payload('slack/app_mention')));

    expect(fn () => Converse::incoming('failing-send', $mention))->toThrow(RuntimeException::class, 'Slack send failed.')
        ->and(app(ConversationStore::class)->agentConversation($mention->thread()->withBot('failing-send')))->toBe('conversation-one');

    Converse::incoming('failing-send', $mention);

    expect(MemoryAgent::$prompts)->toHaveCount(1)
        ->and(slackRequests('chat.postMessage')->filter(fn ($request): bool => ($request['markdown_text'] ?? null) === 'Remembered'))->toHaveCount(1);
});
