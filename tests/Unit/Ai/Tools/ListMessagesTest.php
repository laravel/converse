<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

function nextCursor(string $page): ?string
{
    return preg_match('/^next_before_message_id: (.+)$/m', $page, $matches) === 1 ? $matches[1] : null;
}

it('pages thread messages newest first with a cursor', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    foreach (range(1, 5) as $number) {
        $thread->send("Message {$number}");
    }

    $context->for($thread, function (): void {
        $tool = new ListMessages;
        $first = $tool->handle(new Request(['limit' => 2]));

        expect($first)->toStartWith('<messages>')
            ->toContain("<content>\nMessage 5\n</content>")
            ->toContain("<content>\nMessage 4\n</content>")
            ->not->toContain('Message 3')
            ->and(strpos($first, 'Message 5'))->toBeLessThan((int) strpos($first, 'Message 4'))
            ->and(nextCursor($first))->not->toBeNull();

        $second = $tool->handle(new Request([
            'limit' => 2,
            'before_message_id' => nextCursor($first),
        ]));

        expect($second)->toContain("<content>\nMessage 3\n</content>")
            ->toContain("<content>\nMessage 2\n</content>");

        $last = $tool->handle(new Request(['before_message_id' => nextCursor($second)]));

        expect($last)->toContain("<content>\nMessage 1\n</content>")
            ->and(nextCursor($last))->toBeNull()
            ->and($tool->handle(new Request(['before_message_id' => 'nope'])))
            ->toStartWith('No messages are older than that before_message_id');
    });
});

it('rejects an out of range limit', function (): void {
    new ListMessages()->handle(new Request(['limit' => 500]));
})->throws(ValidationException::class, 'The limit field must not be greater than 200.');

it('rejects an unknown scope', function (): void {
    new ListMessages()->handle(new Request(['scope' => 'everywhere']));
})->throws(ValidationException::class, 'The selected scope is invalid.');

it('pages the active channel transcript newest first', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    Converse::incoming('demo', Message::make(new Thread('fake', 'C1'), 'Channel one', new User('U1'), new DateTimeImmutable)->withMention()->withId('1'));
    Converse::incoming('demo', Message::make(new Thread('fake', 'C1'), 'Channel two', new User('U1'), new DateTimeImmutable)->withMention()->withId('2'));
    Converse::incoming('demo', Message::make(new Thread('fake', 'C1'), 'Channel three', new User('U1'), new DateTimeImmutable)->withMention()->withId('3'));

    $context = app(ThreadContext::class);
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $context->for($thread, function (): void {
        $tool = new ListMessages;
        $first = $tool->handle(new Request(['limit' => 2, 'scope' => 'channel']));

        expect($first)->toContain("<content>\nChannel three\n</content>")
            ->toContain("<content>\nChannel two\n</content>")
            ->not->toContain('Channel one')
            ->and(nextCursor($first))->toBe('2');

        $second = $tool->handle(new Request([
            'scope' => 'channel',
            'before_message_id' => nextCursor($first),
        ]));

        expect($second)->toContain("<content>\nChannel one\n</content>")
            ->and(nextCursor($second))->toBeNull();
    });
});

it('reads a later page without refetching the pages before it', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']),
        'slack.com/api/conversations.history' => function ($request) {
            $latest = (int) ($request->data()['latest'] ?? 1_000);

            return Http::response([
                'ok' => true,
                'messages' => array_map(
                    fn (int $ts): array => ['ts' => (string) $ts, 'user' => 'U1', 'text' => "Message {$ts}"],
                    range($latest - 1, $latest - (int) $request->data()['limit']),
                ),
            ]);
        },
    ]);

    Converse::bot('demo')->connection('slack');
    $thread = Converse::bot('demo')->thread('slack', 'C1', 'T1');

    app(ThreadContext::class)->for($thread, function (): void {
        $tool = new ListMessages;

        $first = $tool->handle(new Request(['limit' => 2, 'scope' => 'channel']));
        expect(nextCursor($first))->toBe('998');

        Http::assertSentCount(2);

        $second = $tool->handle(new Request(['limit' => 2, 'scope' => 'channel', 'before_message_id' => nextCursor($first)]));

        expect($second)->toContain("<content>\nMessage 997\n</content>")
            ->toContain("<content>\nMessage 996\n</content>")
            ->not->toContain('Message 999');

        Http::assertSentCount(3);
    });
});
