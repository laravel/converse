<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunSchedule;
use Laravel\Converse\Tests\Fixtures\ScheduleAgent;

beforeEach(function (): void {
    Converse::fake();
});

it('reports that no schedules are registered', function (): void {
    $this->artisan('converse:schedule:list')
        ->expectsOutputToContain('No bot schedules have been registered.')
        ->assertSuccessful();
});

it('lists every registered schedule with its destination and next due date', function (): void {
    $bot = Converse::agent('support', ScheduleAgent::class)->connection('slack');

    $bot->schedule('Summarize yesterday.', 'digest')->in('slack', 'C0123ABC')->dailyAt('09:00');
    $bot->schedule('Sweep the incidents.', 'sweep')->in('slack', 'C0OPS')->everyFiveMinutes();

    expect(Artisan::call('converse:schedule:list'))->toBe(0)
        ->and(Artisan::output())->toContain('support', 'digest', '0 9 * * *', 'slack:C0123ABC')
        ->toContain('sweep', '*/5 * * * *', 'slack:C0OPS')
        ->toMatch('/Next Due/');
});

it('fires one schedule through the queue', function (): void {
    Bus::fake();

    Converse::agent('support', ScheduleAgent::class)
        ->connection('slack')
        ->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C0123ABC')
        ->daily();

    $this->artisan('converse:schedule:run support digest')
        ->expectsOutputToContain('Schedule [digest] on bot [support] was dispatched.')
        ->assertSuccessful();

    Bus::assertDispatched(RunSchedule::class);
});

it('lists the available schedules when the name is unknown', function (): void {
    Converse::agent('support', ScheduleAgent::class)
        ->connection('slack')
        ->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C0123ABC')
        ->daily();

    $this->artisan('converse:schedule:run support nightly')
        ->expectsOutputToContain('Bot [support] has no schedule named [nightly].')
        ->expectsOutputToContain('digest')
        ->assertFailed();
});

it('reports an unregistered bot', function (): void {
    $this->artisan('converse:schedule:run missing digest')
        ->expectsOutputToContain('Bot [missing] is not registered.')
        ->assertFailed();
});

it('lists the next due date for a schedule that named its event', function (): void {
    Converse::agent('support', ScheduleAgent::class)
        ->connection('slack')
        ->schedule('Summarize yesterday.', 'digest')
        ->in('slack', 'C0123ABC')
        ->name('nightly-digest')
        ->dailyAt('09:00');

    expect(Artisan::call('converse:schedule:list'))->toBe(0)
        ->and(Artisan::output())->toMatch('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/');
});
