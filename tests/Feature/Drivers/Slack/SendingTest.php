<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('posts messages into the thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $sent = $this->driver->sendMessage(new Thread('slack', 'C123', '1700.0'), 'Hello');

    expect($sent->id())->toBe('1700.1')
        ->and($sent->raw())->toBe(['ok' => true, 'ts' => '1700.1'])
        ->and($sent->thread()->channel()->id())->toBe('C123');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage')
        && $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['text'] === 'Hello');
});

it('opens a direct message thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']])]);

    $thread = Converse::directMessage('slack', new User('U123'));

    expect($thread->channel()->id())->toBe('D123')
        ->and($thread->id())->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/conversations.open')
        && $request['users'] === 'U123');
});

it('types a driver opened direct message thread as a direct message', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']])]);

    expect($this->driver->openDirectMessage('U123')->isDirectMessage())->toBeTrue();
});

it('posts cards as Block Kit with a fallback text', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);

    $this->driver->sendMessage(
        new Thread('slack', 'C123'),
        Card::make('Hi')->withChildren(Actions::make(Button::make('go')->withLabel('Go'))),
    );

    Http::assertSent(fn ($request): bool => isset($request['blocks']) && $request['text'] === 'Hi');
});

it('posts approval cards without link previews', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.3'])]);

    $this->driver->requestApproval(new Thread('slack', 'C123', '1700.0'), new Approval('token', [
        new ApprovalTool('call-1', 'SendCard', ['url' => 'https://laravel.com']),
    ]));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage')
        && $request['unfurl_links'] === false
        && $request['unfurl_media'] === false
        && $request['thread_ts'] === '1700.0');
});

it('leaves link previews to Slack for other messages', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.4'])]);

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'See https://laravel.com');

    Http::assertSent(fn ($request): bool => ! isset($request['unfurl_links']) && ! isset($request['unfurl_media']));
});

it('reports a card Slack rejects as too long as an invalid card', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'msg_blocks_too_long'])]);

    $this->driver->sendMessage(new Thread('slack', 'C123'), Card::make('Approval required'));
})->throws(InvalidCardException::class, 'rejected the message as too long');

it('does not let raw Slack cards override transport routing', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);
    $card = Card::make('Safe')->withRaw('slack', [
        'channel' => 'C-OTHER',
        'thread_ts' => 'other-thread',
        'blocks' => [['type' => 'divider']],
    ]);

    $this->driver->sendMessage(new Thread('slack', 'C123', '1700.0'), $card);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0');

    $this->driver->sendMessage(new Thread('slack', 'C123'), $card);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C123'
        && ! isset($request['thread_ts']));
});

it('reacts with Slack shortcodes', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->addReaction(new Thread('slack', 'C123'), '1700.0', Emoji::Party);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'reactions.add')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('deletes messages and removes Slack reactions', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $message = new SentMessage(new Thread('slack', 'C123'), '1700.0');

    $this->driver->deleteMessage($message->thread(), $message->id());
    $this->driver->removeReaction($message->thread(), $message->id(), Emoji::Party);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.delete')
        && $request['channel'] === 'C123'
        && $request['ts'] === '1700.0');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'reactions.remove')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('sets an assistant status while typing in a thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->updateStatus(new Thread('slack', 'C123', '1700.0'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'assistant.threads.setStatus')
        && $request['channel_id'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['status'] === 'is thinking...'
        && ! isset($request['loading_messages']));
});

it('sends a custom assistant status as a loading message', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->updateStatus(new Thread('slack', 'C123', '1700.0'), 'Running get_weather...');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'assistant.threads.setStatus')
        && $request['status'] === 'Running get_weather...'
        && $request['loading_messages'] === ['Running get_weather...']);
});

it('clears the assistant status with an empty status', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->updateStatus(new Thread('slack', 'C123', '1700.0'), status: ThreadStatus::Idle);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'assistant.threads.setStatus')
        && $request['status'] === '');
});

it('does not set an assistant status without a thread', function (): void {
    Http::fake();

    $this->driver->updateStatus(new Thread('slack', 'C123'));

    Http::assertNothingSent();
});

it('throws when Slack reports an API error', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'channel_not_found'])]);

    $this->driver->sendMessage(new Thread('slack', 'nope'), 'Hello');
})->throws(DriverException::class, 'channel_not_found');

it('throws when Slack does not answer with json', function (): void {
    Http::fake(['slack.com/*' => Http::response('Service Unavailable')]);

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');
})->throws(DriverException::class, 'Slack API call [chat.postMessage] failed with error [invalid response].');

it('throws when Slack opens a direct message without a channel', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => []])]);

    $this->driver->openDirectMessage('U123');
})->throws(DriverException::class, 'Unable to resolve a Slack direct message channel.');

it('keeps user mentions in plain text messages while escaping markup', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $this->driver->sendMessage(new Thread('slack', 'C123', '1700.0'), 'Reviewed by <@U123> <!here>');

    Http::assertSent(fn ($request): bool => $request['text'] === 'Reviewed by <@U123> &lt;!here&gt;');
});

it('labels email addresses in Markdown so Slack does not show the mailto link', function (string $markdown, string $expected): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $this->driver->sendMessage(new Thread('slack', 'C123'), Markdown::make($markdown));

    Http::assertSent(fn ($request): bool => $request['markdown_text'] === $expected);
})->with([
    'bare' => ['Mail alice@example.com.', 'Mail [alice@example.com](mailto:alice@example.com).'],
    'bold' => ['Mail **alice@example.com**', 'Mail **[alice@example.com](mailto:alice@example.com)**'],
    'trailing dash' => ['Mail bob@example.co- today', 'Mail bob@example.co- today'],
    'autolink' => ['Mail <alice@example.com>', 'Mail [alice@example.com](mailto:alice@example.com)'],
    'labelled link' => ['[Alice](mailto:alice@example.com)', '[Alice](mailto:alice@example.com)'],
    'inline code' => ['Run `git config user.email alice@example.com`', 'Run `git config user.email alice@example.com`'],
    'fenced code' => ["```\nalice@example.com\n```", "```\nalice@example.com\n```"],
    'url with credentials' => ['https://alice@example.com/repo', 'https://alice@example.com/repo'],
    'slack url link with credentials' => ['<https://alice@example.com/repo>', '<https://alice@example.com/repo>'],
    'mention' => ['Thanks <@U123>', 'Thanks <@U123>'],
    'labelled slack link' => ['Contact **<mailto:support@example.com|support@example.com>**', 'Contact **<mailto:support@example.com|support@example.com>**'],
    'unlabelled slack mailto link' => ['Contact <mailto:ops@example.com>', 'Contact [ops@example.com](mailto:ops@example.com)'],
    'slack url link' => ['See <https://laravel.com|the docs> or <https://laravel.com>', 'See <https://laravel.com|the docs> or <https://laravel.com>'],
]);

it('labels email addresses when editing a message into Markdown', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $this->driver->editMessage(new Thread('slack', 'C123', '1700.0'), '1700.1', Markdown::make('Sent to **bob@example.com**'));

    Http::assertSent(fn ($request): bool => $request['blocks'] === [['type' => 'markdown', 'text' => 'Sent to **[bob@example.com](mailto:bob@example.com)**']]);
});

it('replaces existing blocks when editing a message into Markdown', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $thread = new Thread('slack', 'C123', '1700.0');

    $this->driver->editMessage($thread, '1700.1', Markdown::make('**Done** <@U123>'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.update')
        && $request['channel'] === 'C123'
        && $request['ts'] === '1700.1'
        && $request['blocks'] === [['type' => 'markdown', 'text' => '**Done** <@U123>']]
        && $request['text'] === '**Done** <@U123>'
        && ! isset($request['markdown_text']));
});

it('replaces existing blocks when editing a message into plain text or a card', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $thread = new Thread('slack', 'C123', '1700.0');

    $this->driver->editMessage($thread, '1700.1', 'Plain');
    $this->driver->editMessage($thread, '1700.1', Card::make('Card'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.update') && $request['text'] === 'Plain' && ! isset($request['blocks']));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.update') && $request['text'] === 'Card' && $request['blocks'][0]['type'] === 'header');
});
