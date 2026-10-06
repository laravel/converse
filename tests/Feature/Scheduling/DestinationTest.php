<?php

declare(strict_types=1);

use Laravel\Converse\Channel;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunSchedule;
use Laravel\Converse\Scheduling\ScheduleRegistrar;
use Laravel\Converse\Tests\Fixtures\ScheduleAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    ScheduleAgent::$prompts = [];
    ScheduleAgent::$reply = 'Here is the digest.';

    $this->fake = Converse::fake();

    $this->bot = Converse::agent('support', ScheduleAgent::class)->connection('slack', 'telegram');
});

function fire(string $name = 'digest'): void
{
    app(ScheduleRegistrar::class)->find('support', $name)?->run();
}

/**
 * @return array<int, string>
 */
function delivered(): array
{
    return test()->fake->sent()
        ->map(fn (array $record): string => $record['thread']->encode())
        ->all();
}

it('delivers a scheduled prompt to a canonical channel', function (): void {
    $this->bot->schedule('Summarize yesterday.', 'digest')->in('slack', 'C0123ABC')->daily();

    fire();

    expect(delivered())->toBe(['slack:C0123ABC:']);
});

it('delivers every fire of one schedule', function (): void {
    $this->bot->schedule('Summarize yesterday.', 'digest')->in('slack', 'C0123ABC')->daily();

    fire();
    fire();

    expect(ScheduleAgent::$prompts)->toHaveCount(2)
        ->and(delivered())->toHaveCount(2);
});

it('delivers one turn when a queued run is retried', function (): void {
    $this->bot->schedule('Summarize yesterday.', 'digest')->in('slack', 'C0123ABC')->daily();

    $job = new RunSchedule('support', 'digest');
    $registrar = app(ScheduleRegistrar::class);

    $job->handle($registrar);
    $job->handle($registrar);

    expect(ScheduleAgent::$prompts)->toHaveCount(1)
        ->and(delivered())->toHaveCount(1);
});

it('delivers one turn for every destination', function (): void {
    $this->bot->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C0123ABC')
        ->in('telegram', '-1001234567890')
        ->daily();

    fire();

    expect(delivered())->toBe(['slack:C0123ABC:', 'telegram:-1001234567890:'])
        ->and(ScheduleAgent::$prompts)->toHaveCount(2);
});

it('resolves a channel name to its canonical identifier once', function (): void {
    $this->fake->withChannels(new Channel('C0123ABC', '#incidents'));

    $this->bot->schedule('Summarize yesterday.', 'digest')->in('slack', '#incidents')->daily();
    $this->bot->schedule('Recap yesterday.', 'recap')->in('slack', '#incidents')->daily();

    fire();

    $this->fake->withChannels(new Channel('C-RENAMED', '#incidents'));

    fire('recap');

    expect(delivered())->toBe(['slack:C0123ABC:', 'slack:C0123ABC:']);
});

it('refuses a destination it cannot resolve', function (): void {
    $this->bot->schedule('Summarize yesterday.', 'digest')->in('slack', '#nowhere')->daily();

    fire();
})->throws('Unable to resolve [#nowhere] on the [slack] connection.');

it('delivers a scheduled prompt as a direct message', function (): void {
    $this->fake->withUsers(new User('U1', 'Nuno', 'nunomaduro'));

    $this->bot->schedule('Nudge them.', 'nudge')->in('slack', '@nunomaduro')->daily();

    fire('nudge');

    $this->fake->assertDirectMessageSent('slack', 'U1', 'Here is the digest.');
});

it('refuses a direct message recipient it cannot resolve', function (): void {
    $this->bot->schedule('Nudge them.', 'nudge')->in('telegram', '@stranger')->daily();

    fire('nudge');
})->throws('Unable to resolve [@stranger] on the [telegram] connection.');

it('opens a direct message channel once and reuses it', function (): void {
    $this->fake->withUsers(new User('U1', 'Nuno', 'nunomaduro'));

    $this->bot->schedule('Nudge them.', 'nudge')->in('slack', '@nunomaduro')->daily();
    $this->bot->schedule('Remind them.', 'remind')->in('slack', '@nunomaduro')->daily();

    $expected = new Thread('slack', $this->fake->openDirectMessage('U1')->channel()->id())->encode();

    fire('nudge');
    fire('remind');

    expect(delivered())->toBe([$expected, $expected]);
});

it('reports every destination for display', function (): void {
    $schedule = $this->bot->schedule('Summarize yesterday.', 'digest')
        ->in('slack', '#incidents')
        ->in('slack', 'C0OPS')
        ->in('slack', '@nunomaduro')
        ->in('telegram', '@nunomaduro')
        ->daily();

    expect($schedule->destinations()->all())->toBe([
        'slack:#incidents',
        'slack:C0OPS',
        'slack:@nunomaduro',
        'telegram:@nunomaduro',
    ]);
});

it('delivers a turn for every queued run of one schedule', function (): void {
    $this->bot->schedule('Summarize yesterday.', 'digest')->in('slack', 'C0123ABC')->daily();

    $registrar = app(ScheduleRegistrar::class);
    $first = new RunSchedule('support', 'digest');
    $second = new RunSchedule('support', 'digest');

    $first->handle($registrar);
    $second->handle($registrar);

    expect($first->token())->not->toBe($second->token())
        ->and(delivered())->toHaveCount(2);
});
