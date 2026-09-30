<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\Approval;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Drivers\Web\WebStream;
use Laravel\Converse\Thread;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class WebController
{
    protected const string FAILURE_MESSAGE = 'Something went wrong while handling that message.';

    public function __construct(protected BotRegistrar $registrar, protected ConversationStore $conversations) {}

    public function __invoke(Request $request, string $bot): StreamedResponse
    {
        abort_unless($this->registrar->has($bot) && $this->registrar->get($bot)->hasConnection(WebDriver::CONNECTION), 404);

        $user = $request->user()?->getAuthIdentifier();

        abort_if($user === null || (string) $user === '', 401);

        $request->validate([
            'threadId' => ['nullable', 'string', 'alpha_dash', 'max:255'],
            'runId' => ['nullable', 'string', 'max:255'],
            'messages' => ['nullable', 'array'],
            'messages.*.id' => ['nullable', 'string', 'max:255'],
            'messages.*.role' => ['nullable', 'string', 'max:25'],
            'messages.*.content' => ['nullable', 'string'],
            'resume' => ['nullable', 'array'],
            'resume.*.interruptId' => ['required_with:resume', 'string', 'max:255'],
            'resume.*.payload.approved' => ['nullable', 'boolean'],
        ]);

        $payload = $this->payload($request, (string) $user, $bot);

        return response()->stream(fn (): null => $this->talk($bot, $payload), 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Request $request, string $user, string $bot): array
    {
        $prompt = collect($request->array('messages'))
            ->last(fn (mixed $message): bool => is_array($message) && ($message['role'] ?? 'user') === 'user');

        $prompt = is_array($prompt) ? $prompt : [];
        $conversation = $this->identifier($request->string('threadId')->trim()->value());

        return array_filter([
            'user' => $user,
            'conversation' => $conversation,
            'run' => $this->identifier($request->string('runId')->trim()->value()),
            'id' => $this->identifier(is_string($prompt['id'] ?? null) ? $prompt['id'] : ''),
            'text' => (string) ($prompt['content'] ?? ''),
            'action' => $this->decision($request, $bot, $user, $conversation),
        ], fn (mixed $value): bool => $value !== null);
    }

    protected function identifier(string $given): string
    {
        return $given === '' ? (string) Str::uuid() : $given;
    }

    /**
     * @return array{id: string, value: string}|null
     */
    protected function decision(Request $request, string $bot, string $user, string $conversation): ?array
    {
        $entry = collect($request->array('resume'))->first(fn (mixed $entry): bool => is_array($entry));

        if (! is_array($entry) || ! is_string($entry['interruptId'] ?? null)) {
            return null;
        }

        $approved = (bool) data_get($entry, 'payload.approved', false);

        return [
            'id' => $approved ? Approval::APPROVE_ACTION : Approval::REJECT_ACTION,
            'value' => $this->token($bot, $user, $conversation) ?? $entry['interruptId'],
        ];
    }

    protected function token(string $bot, string $user, string $conversation): ?string
    {
        return $this->conversations->pendingApproval(new Thread(
            WebDriver::CONNECTION,
            WebDriver::channel($user, $conversation),
            directMessage: true,
            bot: $bot,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function talk(string $bot, array $payload): null
    {
        ignore_user_abort(true);
        set_time_limit(0);

        $conversation = (string) $payload['conversation'];

        $stream = app()->instance(WebStream::class, new WebStream(
            WebDriver::channel((string) $payload['user'], $conversation),
            $conversation,
            (string) $payload['run'],
        ));

        $driver = $this->registrar->connection(WebDriver::CONNECTION);

        $queue = config('converse.queue.connection');

        config(['converse.queue.connection' => 'sync']);

        $stream->runStarted();

        try {
            foreach ($driver->events($payload) as $event) {
                $this->registrar->incoming($bot, $event);
            }
        } catch (Throwable $throwable) {
            report($throwable);

            $stream->runError($this->reason($throwable));

            return null;
        } finally {
            config(['converse.queue.connection' => $queue]);
        }

        $stream->runFinished(is_string($payload['id'] ?? null) ? $payload['id'] : null);

        return null;
    }

    protected function reason(Throwable $throwable): string
    {
        return config()->boolean('app.debug') ? $throwable->getMessage() : static::FAILURE_MESSAGE;
    }
}
