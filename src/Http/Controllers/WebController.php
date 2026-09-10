<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Drivers\Web\WebStream;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class WebController
{
    protected const string FAILURE_MESSAGE = 'Something went wrong while handling that message.';

    public function __construct(
        protected BotRegistrar $registrar,
        protected ThreadCoordinator $coordinator,
    ) {}

    public function __invoke(Request $request, string $bot): StreamedResponse
    {
        abort_unless($this->registrar->has($bot) && $this->registrar->registered($bot)->hasConnection(WebDriver::CONNECTION), 404);

        $user = $request->user()?->getAuthIdentifier();

        abort_if($user === null || (string) $user === '', 401);

        $payload = $request->validate([
            'conversation' => ['required', 'string', 'max:255'],
            'id' => ['nullable', 'string', 'max:255'],
            'text' => ['nullable', 'string'],
            'action.id' => ['nullable', 'string', 'max:255'],
            'action.value' => ['nullable', 'string', 'max:2000'],
        ]) + ['user' => (string) $user];

        return response()->stream(fn (): null => $this->talk($bot, $payload), 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function talk(string $bot, array $payload): null
    {
        ignore_user_abort(true);
        set_time_limit(0);

        $stream = app()->instance(WebStream::class, new WebStream(WebDriver::channel(
            (string) $payload['user'], (string) $payload['conversation'],
        )));

        $driver = $this->registrar->connection(WebDriver::CONNECTION);

        $queue = config('converse.queue.connection');

        config(['converse.queue.connection' => 'sync']);

        $steered = false;

        try {
            foreach ($driver->events($payload) as $event) {
                $steered = $event instanceof Message && $this->coordinator->scheduled($bot, $event->thread());

                $this->registrar->incoming($bot, $event);
            }
        } catch (Throwable $throwable) {
            report($throwable);

            $stream->send('error', ['message' => $this->reason($throwable)]);
            $stream->send('done', ['status' => 'failed']);

            return null;
        } finally {
            config(['converse.queue.connection' => $queue]);
        }

        $stream->send('done', ['status' => $steered ? 'steered' : 'completed']);

        return null;
    }

    protected function reason(Throwable $throwable): string
    {
        return config()->boolean('app.debug') ? $throwable->getMessage() : static::FAILURE_MESSAGE;
    }
}
