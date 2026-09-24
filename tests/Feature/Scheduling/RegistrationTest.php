<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Bot;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunSchedule;
use Laravel\Converse\Markdown;
use Laravel\Converse\Scheduling\Schedule;
use Laravel\Converse\Scheduling\ScheduleRegistrar;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ScheduleAgent;
use Laravel\Converse\Thread;

function support(): Bot
{
    return Converse::agent('support', ScheduleAgent::class)->connection('slack', 'telegram');
}

/**
 * @return array<int, Event>
 */
function scheduled(): array
{
    return app(LaravelSchedule::class)->events();
}

it('registers a schedule under its name and returns the builder', function (): void {
    $schedule = support()->schedule('Summarize yesterday.', 'digest');

    expect($schedule)->toBeInstanceOf(Schedule::class)
        ->and($schedule->prompt())->toBe('Summarize yesterday.')
        ->and(Converse::registered('support')->schedules()->all())->toBe(['digest' => $schedule]);
});

it('derives a schedule name from the agent name', function (): void {
    $schedule = support()->schedule('Any important issues on the logs since yesterday morning worth flagging?');

    expect($schedule->scheduleName())->toBe('support')
        ->and(Converse::registered('support')->schedules()->all())->toBe(['support' => $schedule]);
});

it('rejects a schedule whose name cannot be derived', function (): void {
    Converse::agent('!!!', ScheduleAgent::class)->connection('slack')->schedule('Summarize yesterday.');
})->throws('Unable to derive a name for a schedule on bot [!!!]. Pass one explicitly.');

it('rejects a second unnamed schedule on one bot', function (): void {
    $bot = support();

    $bot->schedule('Summarize yesterday.');
    $bot->schedule('Sweep the incidents.');
})->throws('Bot [support] already has a schedule named [support]. Name each schedule when a bot has more than one.');

it('rejects a duplicate schedule name on one bot', function (): void {
    $bot = support();

    $bot->schedule('Summarize yesterday.', 'digest');
    $bot->schedule('Summarize yesterday.', 'digest');
})->throws('Bot [support] already has a schedule named [digest]. Name each schedule when a bot has more than one.');

it('rejects a prompt schedule on a bot without an agent', function (): void {
    Converse::bot('demo', MessageHandler::class)->connection('slack')->schedule('Summarize yesterday.', 'digest');
})->throws('Schedule [digest] on bot [demo] is a prompt, which needs an agent.');

it('refuses a username on a connection that cannot look up users', function (): void {
    config()->set('converse.connections.custom', ['driver' => 'custom']);

    Converse::extend('custom', fn ($app, array $config): NoUserLookupDriver => new NoUserLookupDriver($config));

    Converse::agent('support', ScheduleAgent::class)
        ->connection('custom')
        ->schedule('Nudge them.', 'nudge')
        ->in('custom', '@nuno')
        ->daily();

    app(ScheduleRegistrar::class)->find('support', 'nudge')?->run();
})->throws('The [custom] connection does not support user lookups by name.');

it('rejects a connection the bot is not bound to', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')->in('discord', 'C1');
})->throws('Bot [support] is not bound to the [discord] connection.');

it('accepts the frequency before the destination', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')
        ->weekdays()
        ->dailyAt('09:00')
        ->in('slack', '#support-team');

    $events = scheduled();

    expect($events)->toHaveCount(1)
        ->and($events[0]->getExpression())->toBe('0 9 * * 1-5');
});

it('accepts a connection bound after the schedule but before its destination', function (): void {
    $bot = Converse::agent('support', ScheduleAgent::class);

    $schedule = $bot->schedule('Summarize yesterday.', 'digest')->weekdays()->dailyAt('09:00');

    $bot->connection('slack');

    $schedule->in('slack', '#support-team');

    expect($schedule->destinations()->all())->toBe(['slack:#support-team'])
        ->and(scheduled())->toHaveCount(1);
});

it('rejects a destination bound before the connection it names', function (): void {
    $bot = Converse::agent('support', ScheduleAgent::class);

    $bot->schedule('Summarize yesterday.', 'digest')->in('slack', '#support-team');

    $bot->connection('slack');
})->throws('Bot [support] is not bound to the [slack] connection.');

it('rejects a destination on a bot that has no connection', function (): void {
    Converse::agent('support', ScheduleAgent::class)
        ->schedule('Summarize yesterday.', 'digest')
        ->in('slack', '#support-team');
})->throws('Bot [support] is not bound to the [slack] connection.');

it('rejects a prompt schedule without a destination', function (): void {
    support()->schedule('Summarize yesterday.', 'digest');

    app(ScheduleRegistrar::class)->validate();
})->throws('Schedule [digest] on bot [support] has no destination.');

it('rejects running in the background', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')->runInBackground();
})->throws('A Converse schedule already runs in the background on your queue.');

it('rejects the output-capture methods a queued job never honors', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')->sendOutputTo('somewhere');
})->throws(Error::class, 'Call to undefined method');

it('attaches a schedule to the Laravel scheduler with Converse defaults', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C1')
        ->weekdays()
        ->dailyAt('09:00')
        ->timezone('Europe/Lisbon');

    $events = scheduled();

    expect($events)->toHaveCount(1)
        ->and($events[0]->getExpression())->toBe('0 9 * * 1-5')
        ->and($events[0]->description)->toBe('converse:support:digest')
        ->and($events[0]->timezone)->toBe('Europe/Lisbon')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->onOneServer)->toBeFalse();
});

it('registers every schedule a bot defines with its own destinations', function (): void {
    $bot = support();

    $bot->schedule('Summarize yesterday and flag anything unusual.', 'support-team')
        ->in('slack', '#support-team')
        ->weekdays()
        ->dailyAt('09:00');

    $bot->schedule('Summarize yesterday\'s "cloud" issues and flag anything unusual.', 'support-cloud-team')
        ->in('slack', '#cloud-team')
        ->weekdays()
        ->dailyAt('09:30');

    $events = scheduled();

    expect($bot->schedules()->keys()->all())->toBe(['support-team', 'support-cloud-team'])
        ->and($bot->schedules()['support-team']->destinations()->all())->toBe(['slack:#support-team'])
        ->and($bot->schedules()['support-cloud-team']->destinations()->all())->toBe(['slack:#cloud-team'])
        ->and($events)->toHaveCount(2)
        ->and($events[0]->description)->toBe('converse:support:support-team')
        ->and($events[0]->getExpression())->toBe('0 9 * * 1-5')
        ->and($events[1]->description)->toBe('converse:support:support-cloud-team')
        ->and($events[1]->getExpression())->toBe('30 9 * * 1-5');
});

it('keeps an explicit name and overlapping choice', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C1')
        ->name('nightly-digest')
        ->withoutOverlapping(30)
        ->onOneServer()
        ->hourly();

    $events = scheduled();

    expect($events[0]->description)->toBe('nightly-digest')
        ->and($events[0]->expiresAt)->toBe(30)
        ->and($events[0]->onOneServer)->toBeTrue();
});

it('carries the remaining scheduler attributes onto the event', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C1')
        ->daily()
        ->user('forge')
        ->evenWhenPaused()
        ->withAttributes(['tag' => 'digest']);

    $event = scheduled()[0];

    expect($event->user)->toBe('forge')
        ->and($event->evenWhenPaused)->toBeTrue()
        ->and($event->attributes)->toBe(['tag' => 'digest']);
});

it('applies the configured default timezone', function (): void {
    config()->set('converse.schedules.timezone', 'Europe/Lisbon');

    support()->schedule('Summarize yesterday.', 'digest')->in('slack', 'C1')->daily();

    expect(scheduled()[0]->timezone)->toBe('Europe/Lisbon');
});

it('enqueues the schedule job when the cron ticks', function (): void {
    Bus::fake();

    support()->schedule('Summarize yesterday.', 'digest')->in('slack', 'C1')->daily();

    scheduled()[0]->run(app());

    Bus::assertDispatched(
        RunSchedule::class,
        fn (RunSchedule $job): bool => $job->bot() === 'support'
            && $job->schedule() === 'digest'
            && $job->displayName() === 'converse:support:digest',
    );
});

it('fails a schedule job the bot no longer declares', function (): void {
    Converse::agent('support', ScheduleAgent::class)->connection('slack');

    new RunSchedule('support', 'digest')->handle(app(ScheduleRegistrar::class));
})->throws('Bot [support] has no schedule named [digest].');

it('replays filters, rejections, and hooks onto the event', function (): void {
    $ran = [];

    support()->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C1')
        ->everyMinute()
        ->environments('testing')
        ->evenInMaintenanceMode()
        ->when(fn (): bool => true)
        ->skip(fn (): bool => false)
        ->before(function () use (&$ran): void {
            $ran[] = 'before';
        })
        ->onSuccess(function () use (&$ran): void {
            $ran[] = 'success';
        })
        ->after(function () use (&$ran): void {
            $ran[] = 'after';
        })
        ->then(function () use (&$ran): void {
            $ran[] = 'then';
        })
        ->onFailure(function () use (&$ran): void {
            $ran[] = 'failure';
        });

    $event = scheduled()[0];

    expect($event->environments)->toBe(['testing'])
        ->and($event->evenInMaintenanceMode)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeTrue();

    $event->callBeforeCallbacks(app());

    $event->exitCode = 0;
    $event->callAfterCallbacks(app());

    expect($ran)->toBe(['before', 'success', 'after', 'then']);
});

it('records every ping hook for replay onto the event', function (): void {
    support()->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C1')
        ->daily()
        ->pingBefore('https://example.com/before')
        ->pingBeforeIf(true, 'https://example.com/before-if')
        ->thenPing('https://example.com/then')
        ->thenPingIf(true, 'https://example.com/then-if')
        ->pingOnSuccess('https://example.com/success')
        ->pingOnSuccessIf(true, 'https://example.com/success-if')
        ->pingOnFailure('https://example.com/failure')
        ->pingOnFailureIf(true, 'https://example.com/failure-if');

    expect(scheduled())->toHaveCount(1);
});

class NoUserLookupDriver extends Driver
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($thread, '1');
    }
}
