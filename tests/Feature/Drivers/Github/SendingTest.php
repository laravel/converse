<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    config()->set('converse.connections.github.app_id', '12345');
    config()->set('converse.connections.github.private_key', githubPrivateKey());

    $this->driver = Converse::connection('github');
});

it('comments on the issue behind a thread', function (): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 5002])]);

    $sent = $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), Markdown::make('**Shipped.**'));

    expect($sent->id())->toBe('comment:5002');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/42/comments'
        && ($request['body'] ?? null) === '**Shipped.**'
        && $request->hasHeader('Authorization', 'Bearer ghs_test')
        && $request->hasHeader('X-GitHub-Api-Version', '2022-11-28'));
});

it('replies inside a pull request review thread', function (): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 7003])]);

    $sent = $this->driver->sendMessage(new Thread('github', 'laravel/converse', '17:review:7001'), 'On it.');

    expect($sent->id())->toBe('review_comment:7003');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/laravel/converse/pulls/17/comments/7001/replies'
        && ($request['body'] ?? null) === 'On it.');
});

it('renders a card as GitHub flavored markdown', function (): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 5003])]);

    $card = Card::make('Deploy finished')->withSubtitle('production')->add(Text::make('Took 42 seconds.'));

    $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), $card);

    Http::assertSent(fn ($request): bool => ($request['body'] ?? null) === "**Deploy finished**\n\n_production_\n\nTook 42 seconds.");
});

it('refuses to comment without an issue or pull request', function (): void {
    githubFake();

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse'), 'Hello'))
        ->toThrow(DriverException::class, 'GitHub messages require an issue or pull request thread.');

    Http::assertNothingSent();
});

it('edits every kind of GitHub comment', function (string $messageId, string $url): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 1])]);

    $sent = $this->driver->editMessage(new Thread('github', 'laravel/converse', '42'), $messageId, 'Updated.');

    expect($sent->id())->toBe($messageId);

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && $request->url() === $url
        && ($request['body'] ?? null) === 'Updated.');
})->with([
    ['comment:5001', 'https://api.github.com/repos/laravel/converse/issues/comments/5001'],
    ['review_comment:7002', 'https://api.github.com/repos/laravel/converse/pulls/comments/7002'],
    ['issue:42', 'https://api.github.com/repos/laravel/converse/issues/42'],
]);

it('refuses to work with a message identifier it did not issue', function (): void {
    githubFake();

    expect(fn () => $this->driver->editMessage(new Thread('github', 'laravel/converse', '42'), '5001', 'Updated.'))
        ->toThrow(DriverException::class, 'Unable to resolve the GitHub comment [5001].');
});

it('deletes a comment', function (): void {
    githubFake(['api.github.com/*' => Http::response([], 204)]);

    $this->driver->deleteMessage(new Thread('github', 'laravel/converse', '42'), 'comment:5001');

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/comments/5001');
});

it('refuses to delete an issue body', function (): void {
    githubFake();

    expect(fn () => $this->driver->deleteMessage(new Thread('github', 'laravel/converse', '42'), 'issue:42'))
        ->toThrow(DriverException::class, 'GitHub cannot delete the body of an issue or pull request.');

    Http::assertNothingSent();
});

it('maps reactions onto the GitHub reaction contents', function (): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 1])]);

    $thread = new Thread('github', 'laravel/converse', '42');

    $this->driver->addReaction($thread, 'comment:5001', Emoji::Thinking);
    $this->driver->addReaction($thread, 'issue:42', 'hooray');
    $this->driver->addReaction($thread, 'review_comment:7002', '+1');

    expect(githubRequests()->map(fn ($request): string => $request->url().'|'.$request['content'])->all())->toBe([
        'https://api.github.com/repos/laravel/converse/issues/comments/5001/reactions|confused',
        'https://api.github.com/repos/laravel/converse/issues/42/reactions|hooray',
        'https://api.github.com/repos/laravel/converse/pulls/comments/7002/reactions|+1',
    ]);
});

it('refuses reactions GitHub does not offer', function (): void {
    githubFake();

    expect(fn () => $this->driver->addReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Fire))
        ->toThrow(DriverException::class, 'GitHub only supports the reactions [+1, -1, laugh, confused, heart, hooray, rocket, eyes].');

    Http::assertNothingSent();
});

it('removes only the reaction the bot left itself', function (): void {
    githubFake(['api.github.com/*' => Http::response([
        ['id' => 11, 'content' => 'eyes', 'user' => ['login' => 'janedoe']],
        ['id' => 12, 'content' => 'rocket', 'user' => ['login' => 'converse[bot]']],
        ['id' => 13, 'content' => 'eyes', 'user' => ['login' => 'converse[bot]']],
    ])]);

    $this->driver->removeReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Eyes);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/comments/5001/reactions/13');
});

it('leaves reactions alone when the bot has not reacted', function (): void {
    githubFake(['api.github.com/*' => Http::response([['id' => 11, 'content' => 'eyes', 'user' => ['login' => 'janedoe']]])]);

    $this->driver->removeReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Eyes);

    expect(githubRequests())->toHaveCount(1);
});

it('reports rejected GitHub API calls', function (): void {
    githubFake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello'))
        ->toThrow(DriverRequestException::class, 'GitHub API call [POST repos/laravel/converse/issues/42/comments] failed with status [404] and error [Not Found].');
});

it('reports a comment GitHub rejects as too long as an invalid card', function (): void {
    githubFake(['api.github.com/*' => Http::response([
        'message' => 'Validation Failed',
        'errors' => [['resource' => 'IssueComment', 'code' => 'unprocessable', 'field' => 'data', 'message' => 'Body is too long (maximum is 65536 characters)']],
    ], 422)]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), Card::make('Approval required')))
        ->toThrow(InvalidCardException::class, 'GitHub API call [POST repos/laravel/converse/issues/42/comments] rejected the message as too long.');
});

it('reports other GitHub validation errors as rejected calls', function (): void {
    githubFake(['api.github.com/*' => Http::response([
        'message' => 'Validation Failed',
        'errors' => [['resource' => 'IssueComment', 'code' => 'missing_field', 'field' => 'body']],
    ], 422)]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello'))
        ->toThrow(DriverRequestException::class, 'failed with status [422]');
});

it('posts plain text literally and markdown as written', function (): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 5004])]);

    $thread = new Thread('github', 'laravel/converse', '42');

    $this->driver->sendMessage($thread, '# Ping @janedoe about <details> & *more* [here](x)');
    $this->driver->sendMessage($thread, Markdown::make('Ping @janedoe about <details>'));

    expect(githubRequests()->map(fn ($request): string => $request['body'])->all())->toBe([
        '\\# Ping @&#8203;janedoe about \\<details\\> \\& \\*more\\* \\[here\\](x)',
        'Ping @janedoe about <details>',
    ]);
});

it('maps every portable reaction onto its GitHub content', function (Emoji $emoji, string $content): void {
    githubFake(['api.github.com/*' => Http::response(['id' => 1])]);

    $this->driver->addReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', $emoji);

    Http::assertSent(fn ($request): bool => ($request['content'] ?? null) === $content);
})->with([
    [Emoji::ThumbsUp, '+1'],
    [Emoji::ThumbsDown, '-1'],
    [Emoji::Laugh, 'laugh'],
    [Emoji::Thinking, 'confused'],
    [Emoji::Heart, 'heart'],
    [Emoji::Party, 'hooray'],
    [Emoji::Rocket, 'rocket'],
    [Emoji::Eyes, 'eyes'],
]);

it('pages through reactions to find the one the bot left', function (): void {
    githubFake();
    Http::fake(fn ($request) => match (true) {
        $request->method() === 'DELETE' => Http::response([], 204),
        str_contains($request->url(), '&page=1') => Http::response(collect(range(1, 100))
            ->map(fn (int $id): array => ['id' => $id, 'content' => 'eyes', 'user' => ['login' => 'janedoe']])
            ->all()),
        default => Http::response([['id' => 101, 'content' => 'eyes', 'user' => ['login' => 'Converse[bot]']]]),
    });

    $this->driver->removeReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Eyes);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/comments/5001/reactions/101');
});
