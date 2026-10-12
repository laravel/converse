<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Enums\MessageType;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ScheduleAgent;
use Laravel\Converse\Tests\Fixtures\SteerAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    ScheduleAgent::$prompts = [];
    ScheduleAgent::$reply = 'Here is the digest.';
    SteerAgent::$prompts = [];
    SteerAgent::$midStream = null;

    $this->fake = Converse::fake();
    $this->thread = new Thread('slack', 'C1');
});

it('runs an agent turn for a thread prompted outside of an inbound event', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Summarize yesterday.');

    $this->fake->assertSent('Here is the digest.');

    expect(ScheduleAgent::$prompts)->toHaveCount(1)
        ->and(ScheduleAgent::$prompts[0])->toContain('Summarize yesterday.')
        ->and(ScheduleAgent::$prompts[0])->toContain(AgentRunner::SILENT);
});

it('stores a scheduled turn as its own message type and reconstructs it', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Summarize yesterday.', key: 'digest');

    $row = MessageModel::query()->where('role', 'user')->sole();

    expect($row->type)->toBe(MessageType::Scheduled)
        ->and($row->external_id)->toBe('schedule:support:digest')
        ->and($row->external_user)->toBe(User::anonymous()->toArray())
        ->and($row->toEvent()->isScheduled())->toBeTrue();
});

it('drops a repeated ask carrying the same label', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    $thread = Converse::get('support')->thread('slack', 'C1');

    $thread->prompt('Summarize yesterday.', key: 'digest');
    $thread->prompt('Summarize yesterday.', key: 'digest');

    expect($this->fake->sent())->toHaveCount(1)
        ->and(MessageModel::query()->where('role', 'user')->count())->toBe(1);
});

it('keeps every unlabelled ask', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    $thread = Converse::get('support')->thread('slack', 'C1');

    $thread->prompt('Summarize yesterday.');
    $thread->prompt('Summarize yesterday.');

    expect(MessageModel::query()->where('role', 'user')->count())->toBe(2);
});

it('suppresses delivery when the agent reports nothing', function (): void {
    ScheduleAgent::$reply = AgentRunner::SILENT;

    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Report only when there are alerts.');

    $this->fake->assertNothingSent();

    expect($this->fake->statuses()->last()['status'])->toBe(ThreadStatus::Idle);
});

it('delivers a scheduled report that merely quotes the silence marker', function (): void {
    ScheduleAgent::$reply = 'Two alerts fired. The marker '.AgentRunner::SILENT.' means there was nothing to report.';

    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Report only when there are alerts.');

    $this->fake->assertSent(ScheduleAgent::$reply);
});

it('suppresses delivery when the silence marker is padded with whitespace', function (): void {
    ScheduleAgent::$reply = "\n  ".AgentRunner::SILENT."  \n";

    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Report only when there are alerts.');

    $this->fake->assertNothingSent();
});

it('delivers an answer that merely mentions the silence marker on a human turn', function (): void {
    ScheduleAgent::$reply = AgentRunner::SILENT;

    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::incoming('support', Message::make($this->thread, 'What does that marker mean?', new User('U1'), new DateTimeImmutable)->withMention()->withId('M1'));

    $this->fake->assertSent(AgentRunner::SILENT);
});

it('refuses to prompt a thread that is not bound to a bot', function (): void {
    $this->thread->prompt('Summarize yesterday.');
})->throws('Unable to prompt a thread that is not bound to a bot.');

it('refuses to prompt a bot that has no agent', function (): void {
    Converse::bot('demo', MessageHandler::class)->connection('slack');

    Converse::get('demo')->thread('slack', 'C1')->prompt('Sweep the incidents.');
})->throws('Bot [demo] has no agent, so it cannot be prompted. Define the bot with [Converse::agent()].');

it('lets a person outrank a scheduled prompt in the same batch', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    $bot = Converse::get('support');
    $manager = app(ConcurrencyManager::class);

    $manager->dispatch($bot, Message::make($this->thread, 'Post the standup prompt.', User::anonymous(), new DateTimeImmutable)->withScheduled()->withId('schedule:support:standup:now'));
    $manager->dispatch($bot, Message::make($this->thread, 'What is the status?', new User('U1'), new DateTimeImmutable)->withDirectMessage()->withId('M1'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);

    new ProcessPendingMessages($this->thread->withBot('support'))->handle($manager);
    new ProcessPendingMessages($this->thread->withBot('support'), 1)->handle($manager);

    expect(ScheduleAgent::$prompts)->toHaveCount(1)
        ->and(ScheduleAgent::$prompts[0])->toMatch('/Post the standup prompt\..*What is the status\?/s')
        ->and(ScheduleAgent::$prompts[0])->not->toContain(AgentRunner::SILENT);
});

it('never steers an in-flight run with a scheduled turn', function (): void {
    Converse::agent('support', SteerAgent::class)->connection('slack');

    SteerAgent::$midStream = function (): void {
        Converse::get('support')->thread('slack', 'C1')->prompt('Time for the digest.', key: 'digest');

        test()->travel(1050)->milliseconds();
    };

    Converse::incoming('support', Message::make($this->thread, 'What is the status?', new User('U1'), new DateTimeImmutable)->withMention()->withId('M1'));

    expect(SteerAgent::$prompts)->toHaveCount(2)
        ->and(SteerAgent::$prompts[0])->toContain('What is the status?')
        ->and(SteerAgent::$prompts[0])->not->toContain('Time for the digest.')
        ->and(SteerAgent::$prompts[1])->toContain('Time for the digest.')
        ->and($this->fake->sent())->toHaveCount(2);
});

it('answers a reply in the thread its scheduled message started', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Summarize yesterday.');

    Converse::incoming('support', Message::make(new Thread('slack', 'C1', 'fake-1'), 'Can you expand on that?', new User('U1'), new DateTimeImmutable)->withId('M1'));

    expect(ScheduleAgent::$prompts)->toHaveCount(2)
        ->and(ScheduleAgent::$prompts[1])->toContain('Can you expand on that?');
});

it('ignores a reply in a thread somebody else started', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Summarize yesterday.');

    Converse::incoming('support', Message::make(new Thread('slack', 'C1', '1700000000.000042'), 'Just chatting between us.', new User('U1'), new DateTimeImmutable)->withId('M2'));

    expect(ScheduleAgent::$prompts)->toHaveCount(1);
});

it('does not route a scheduled turn to a classic message handler', function (): void {
    $handled = [];

    MessageHandler::$callback = function (Message $message) use (&$handled): void {
        $handled[] = $message->text();
    };

    Converse::bot('demo', MessageHandler::class)->connection('slack');

    Converse::incoming('demo', Message::make($this->thread, 'Sweep the incidents.', User::anonymous(), new DateTimeImmutable)->withScheduled()->withId('schedule:demo:sweep'));

    expect($handled)->toBeEmpty();
});
