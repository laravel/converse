<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use PHPUnit\Framework\AssertionFailedError;

function directMessage(string $text): Message
{
    return Message::make(
        thread: new Thread('telegram', 'C1'),
        text: $text,
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    )->withDirectMessage();
}

beforeEach(function (): void {
    $this->fake = Converse::fake();
    DirectMessageHandler::$callback = function (Message $message): void {
        $thread = $message->thread();
        $thread->subscribe();

        $thread->send('Hello '.$message->text());
        $thread->send(Card::make('A card')->withFallback('card fallback'));
    };

    Converse::bot('support', DirectMessageHandler::class)
        ->connection('telegram');
});

it('records sends for assertions', function (): void {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('Hello world');
    $this->fake->assertSent('card fallback');
    $this->fake->assertSent(fn ($content, Thread $thread): bool => $thread->channel()->id() === 'C1');
});

it('fails the assertion when nothing matches', function (): void {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('never sent');
})->throws(AssertionFailedError::class);

it('asserts nothing was sent', function (): void {
    $this->fake->assertNothingSent();

    Converse::incoming('support', directMessage('world'));

    expect(fn () => $this->fake->assertNothingSent())->toThrow(AssertionFailedError::class);
});

it('asserts a message was not sent and counts sends', function (): void {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertNotSent('Goodbye');
    $this->fake->assertSentCount(2);

    expect(fn () => $this->fake->assertNotSent('Hello world'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertSentCount(1))->toThrow(AssertionFailedError::class);
});

it('asserts edits, deletions, and reactions', function (): void {
    $thread = new Thread('telegram', 'C9');

    $thread->edit('M1', 'Updated');
    $thread->delete('M2');
    $thread->addReaction('M1', Emoji::ThumbsUp);
    $thread->removeReaction('M1', Emoji::Eyes);

    $this->fake->assertEdited('Updated');
    $this->fake->assertDeleted('M2');
    $this->fake->assertDeleted();
    $this->fake->assertReactionAdded(Emoji::ThumbsUp);
    $this->fake->assertReactionAdded();
    $this->fake->assertReactionRemoved(Emoji::Eyes);

    expect(fn () => $this->fake->assertEdited('Original'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertDeleted('M1'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertReactionAdded(Emoji::Rocket))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertReactionRemoved(Emoji::ThumbsUp))->toThrow(AssertionFailedError::class);
});

it('asserts the absence of edits, deletions, reactions, and attachments', function (): void {
    $thread = new Thread('telegram', 'C9');

    $this->fake->assertNotEdited();
    $this->fake->assertNotDeleted();
    $this->fake->assertReactionNotAdded();
    $this->fake->assertAttachmentNotSent();

    $thread->edit('M1', 'Updated');
    $thread->delete('M2');
    $thread->addReaction('M1', Emoji::ThumbsUp);

    $this->fake->assertNotEdited('Original');
    $this->fake->assertNotDeleted('M1');
    $this->fake->assertReactionNotAdded(Emoji::Rocket);

    expect(fn () => $this->fake->assertNotEdited('Updated'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertNotDeleted())->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertReactionNotAdded(Emoji::ThumbsUp))->toThrow(AssertionFailedError::class);
});

it('asserts statuses and approvals', function (): void {
    $thread = new Thread('telegram', 'C9');
    $approval = new Approval('token', [new ApprovalTool('call-1', 'refund')]);

    $this->fake->assertNoApprovalRequested();

    $thread->updateStatus('Searching');
    $thread->updateStatus(ThreadStatus::Thinking);
    $request = $thread->requestApproval($approval);
    $thread->resolveApproval($approval, $request, $approval->decisions(true));

    $this->fake->assertStatus('Searching');
    $this->fake->assertStatus(ThreadStatus::Thinking);
    $this->fake->assertStatus(ThreadStatus::Thinking->value);
    $this->fake->assertApprovalRequested('refund');
    $this->fake->assertApprovalResolved(approved: true);

    expect(fn () => $this->fake->assertStatus('Thinking'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertApprovalRequested('delete'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertApprovalResolved(approved: false))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->fake->assertNoApprovalRequested())->toThrow(AssertionFailedError::class);
});

it('posts into a thread without an inbound event', function (): void {
    new Thread('telegram', 'C9', '42')->send('Deploy finished');

    $this->fake->assertSent(fn ($content, Thread $thread): bool => $content === 'Deploy finished'
        && $thread->channel()->id() === 'C9'
        && $thread->id() === '42');
});

it('posts a message through an active channel', function (): void {
    new Thread('telegram', 'C9')->send('Deploy finished');

    $this->fake->assertSent(fn ($content, Thread $thread): bool => $content === 'Deploy finished'
        && $thread->channel()->id() === 'C9'
        && $thread->id() === null);
});

it('keeps real side effects like subscriptions observable', function (): void {
    Converse::incoming('support', directMessage('world'));

    $thread = Converse::bot('support')->thread('telegram', 'C1');

    expect($thread->isSubscribed())->toBeTrue();
});

it('verifies any request and yields no inbound events', function (): void {
    $fake = Converse::fake();

    expect($fake->verify(Request::create('/converse/slack', 'POST')))->toBeTrue()
        ->and(iterator_to_array($fake->events(payload('slack/app_mention'))))->toBeEmpty();
});
