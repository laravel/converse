<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\Drivers\TreatsDirectMessagesAsMentions;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

function sendToMentionBot(string $bot = 'support'): void
{
    test()->postJson("/converse/{$bot}/web", ['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hello']]])->assertAccepted();
}

it('answers on web with the bot make:bot generates', function (): void {
    Converse::bot('support', GeneratedStubBot::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Pascal']));

    sendToMentionBot();

    expect(RunEvent::query()->orderBy('sequence')->pluck('payload')->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->all())->toBe(['hello', 'Hello, there!'])
        ->and(ThreadModel::query()->sole()->subscribed_at)->toBeNull();
});

it('lets a direct message handler win over the mention handler', function (): void {
    Converse::bot('support', DirectAndMentionBot::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));

    sendToMentionBot();

    expect(json_encode(RunEvent::query()->pluck('payload')))->toContain('From the direct message handler.')->not->toContain('From the mention handler.');
});

it('leaves direct messages on other platforms to a mention-only bot unanswered', function (): void {
    Converse::fake();

    $bot = Converse::bot('support', GeneratedStubBot::class)->connection('slack');
    $thread = new Thread('slack', 'D1', directMessage: true, bot: 'support');

    expect(app(EventRouter::class)->answers($bot, new Message($thread, 'hello', new User('U1'), new DateTimeImmutable, isDirectMessage: true), $thread))->toBeFalse();
});

it('lets any driver that treats direct messages as mentions answer them with the mention handler', function (): void {
    bindConnection(new DirectMessagesAsMentionsDriver(['name' => 'custom']), 'custom');

    $bot = Converse::bot('support', GeneratedStubBot::class)->connection('custom');
    $thread = new Thread('custom', 'D1', directMessage: true, bot: 'support');

    expect(app(EventRouter::class)->answers($bot, new Message($thread, 'hello', new User('U1'), new DateTimeImmutable, isDirectMessage: true), $thread))->toBeTrue();
});

class DirectMessagesAsMentionsDriver extends BareReactingDriver implements TreatsDirectMessagesAsMentions {}

class GeneratedStubBot implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Hello, '.($message->user()->name() ?? 'there').'!');
    }
}

class DirectAndMentionBot implements HandlesDirectMessages, HandlesMentions
{
    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send('From the direct message handler.');
    }

    public function handleMention(Message $message): void
    {
        $message->thread()->send('From the mention handler.');
    }
}
