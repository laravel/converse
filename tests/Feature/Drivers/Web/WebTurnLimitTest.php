<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello back');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');
    Converse::bot('other', DirectMessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

function sendTurns(int $count, string $bot = 'helper', string $prefix = 'turn'): void
{
    foreach (range(1, $count) as $turn) {
        postWebTurn("message {$turn}", $bot, "{$prefix}-{$turn}", "{$prefix}-thread-{$turn}")->assertAccepted();
    }
}

it('limits how many turns one user may start across threads', function (): void {
    sendTurns(10);

    $runs = Run::query()->count();

    postWebTurn('one more', 'helper', 'm-11', 'thread-11')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('retryAfter', fn (int $seconds): bool => $seconds >= 1 && $seconds <= 60)
        ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'Too many messages. Try again in'));

    expect(Run::query()->count())->toBe($runs);
});

it('lets the user send again once the window has passed', function (): void {
    sendTurns(10);

    $this->travel(61)->seconds();

    postWebTurn('later', 'helper', 'm-later', 'thread-later')->assertAccepted();
});

it('counts each user and bot on its own', function (): void {
    sendTurns(10);

    postWebTurn('another bot', 'other', 'm-other', 'thread-other')->assertAccepted();

    $this->actingAs(new GenericUser(['id' => 8]));

    postWebTurn('another user', 'helper', 'm-user', 'thread-user')->assertAccepted();
});

it('does not count a message the server refuses', function (): void {
    postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertAccepted();

    foreach (range(1, 15) as $attempt) {
        postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertConflict();
    }

    sendTurns(9);
});

it('does not count a message stored by a run that did not complete', function (): void {
    postWebTurn('hello', 'helper')->assertAccepted();
    Run::query()->update(['status' => RunStatus::Failed]);

    postWebTurn('hello', 'helper')->assertConflict();

    sendTurns(9);
});

it('gives back the count of a turn that loses the race for its thread', function (): void {
    RateLimiter::for('converse-send', fn (Request $request): Limit => Limit::perMinute(1)->by('everyone'));

    app()->instance(RunStore::class, new class extends DatabaseRunStore
    {
        protected bool $raced = false;

        public function claim(Thread $thread, string $runId, int $timeoutSeconds, ?string $messageId = null): bool
        {
            if (! $this->raced) {
                $this->raced = true;

                return false;
            }

            return parent::claim($thread, $runId, $timeoutSeconds, $messageId);
        }
    });

    postWebTurn('raced', 'helper')->assertConflict();

    postWebTurn('again', 'helper', 'm-2', 'thread-2')->assertAccepted();
});

it('uses the limiter the application defines', function (): void {
    RateLimiter::for('converse-send', fn (Request $request): Limit => Limit::perMinute(2)->by('everyone'));

    sendTurns(2);

    postWebTurn('third', 'helper', 'm-3', 'thread-3')->assertTooManyRequests();
});

it('lets the application turn the limit off', function (): void {
    RateLimiter::for('converse-send', fn (Request $request): Limit => Limit::none());

    sendTurns(15);
});

it('admits every turn without a converse-send limiter', function (): void {
    app()->instance(CacheRateLimiter::class, new CacheRateLimiter(cache()->driver()));

    sendTurns(15);
});

it('answers with the response the limiter returns', function (): void {
    RateLimiter::for('converse-send', fn (Request $request): JsonResponse => new JsonResponse(['message' => 'Closed for today.'], 503));

    postWebTurn('hello', 'helper')->assertServiceUnavailable()->assertJsonPath('message', 'Closed for today.');

    expect(Run::query()->count())->toBe(0);
});

it("answers with the limit's own response", function (): void {
    RateLimiter::for('converse-send', fn (Request $request): Limit => Limit::perMinute(1)->by('everyone')->response(
        fn (Request $request, array $headers): ResponseFactory|Response => response('Slow down.', 429, $headers),
    ));

    sendTurns(1);

    postWebTurn('second', 'helper', 'm-2', 'thread-2')
        ->assertTooManyRequests()
        ->assertSeeText('Slow down.')
        ->assertHeader('Retry-After');
});

it('limits how many turns one user may run at once', function (): void {
    Queue::fake();
    config()->set('converse.connections.web.concurrent_turns', 2);

    postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertAccepted();
    postWebTurn('second', 'helper', 'm-2', 'thread-2')->assertAccepted();

    postWebTurn('third', 'helper', 'm-3', 'thread-3')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'concurrent_turn_limit')
        ->assertHeaderMissing('Retry-After');

    expect(RateLimiter::attempts('converse-send:'.GenericUser::class.':7|helper|web'))->toBe(2);

    postWebTurn('another bot', 'other', 'm-4', 'thread-4')->assertAccepted();

    $this->actingAs(new GenericUser(['id' => 8]));

    postWebTurn('another user', 'helper', 'm-5', 'thread-5')->assertAccepted();
});

it('does not hold an expired run against the user', function (): void {
    Queue::fake();
    config()->set('converse.connections.web.concurrent_turns', 1);

    postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertAccepted();

    $this->travel(91)->seconds();

    postWebTurn('second', 'helper', 'm-2', 'thread-2')->assertAccepted();
});

it('refuses a turn that races past the early check to the running turns cap', function (): void {
    Queue::fake();
    config()->set('converse.connections.web.concurrent_turns', 1);

    $runs = new class extends DatabaseRunStore
    {
        public bool $racing = false;

        public function liveRunCount(Thread $channel): int
        {
            if ($this->racing) {
                $this->racing = false;

                return 0;
            }

            return parent::liveRunCount($channel);
        }
    };

    app()->instance(RunStore::class, $runs);

    postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertAccepted();

    $runs->racing = true;

    postWebTurn('second', 'helper', 'm-2', 'thread-2')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'concurrent_turn_limit');

    expect(Run::query()->count())->toBe(1);
});

it('refuses a turn that races past the early check to the rate limit', function (): void {
    $limiter = new class(cache()->driver()) extends CacheRateLimiter
    {
        public function tooManyAttempts($key, $maxAttempts): bool
        {
            return false;
        }
    };

    $limiter->for('converse-send', fn (Request $request): Limit => Limit::perMinute(1)->by('everyone'));

    app()->instance(CacheRateLimiter::class, $limiter);

    postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertAccepted();

    postWebTurn('second', 'helper', 'm-2', 'thread-2')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'rate_limited');

    expect(Run::query()->count())->toBe(1);
});

it('frees the slot of a run that finished before it would have expired', function (): void {
    Queue::fake();
    config()->set('converse.connections.web.concurrent_turns', 1);

    postWebTurn('first', 'helper', 'm-1', 'thread-1')->assertAccepted();
    Run::query()->update(['status' => RunStatus::Completed]);

    postWebTurn('second', 'helper', 'm-2', 'thread-2')->assertAccepted();
});

it('lets the application allow any number of turns at once', function (): void {
    Queue::fake();
    config()->set('converse.connections.web.concurrent_turns', 0);

    sendTurns(5);
});
