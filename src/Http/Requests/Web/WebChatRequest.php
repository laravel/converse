<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Thread;

class WebChatRequest extends FormRequest
{
    protected ?string $threadId = null;

    protected ?string $runId = null;

    public function authorize(BotRegistrar $registrar): bool
    {
        $bot = (string) $this->route('bot');

        abort_unless($registrar->has($bot), 404);

        $registered = $registrar->registered($bot);

        abort_unless($registered->isAgentBot() && $registered->hasConnection($this->connectionName()), 404);

        return $this->user() instanceof Authenticatable;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'threadId' => ['nullable', 'string', 'alpha_dash', 'max:64'],
            'messages' => ['required_without:resume', 'array'],
            'messages.*' => ['array'],
            'messages.*.id' => ['nullable', 'string'],
            'messages.*.role' => ['required', 'string'],
            'messages.*.content' => ['nullable'],
            'resume' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && ! $this->chat()->message() instanceof UserMessage && ! $this->chat()->decisions() instanceof Decisions) {
                    $validator->errors()->add('messages', 'The turn has no user message.');
                }
            },
        ];
    }

    public function bot(): Bot
    {
        return $this->container->make(BotRegistrar::class)->registered((string) $this->route('bot'));
    }

    public function connectionName(): string
    {
        return (string) $this->route('connection');
    }

    public function participant(): Authenticatable
    {
        return $this->user() ?? throw new ShouldNotHappenException('A web turn reached the controller without a user.');
    }

    public function threadId(): string
    {
        return $this->threadId ??= $this->string('threadId')->toString() ?: (string) Str::uuid7();
    }

    public function runId(): string
    {
        return $this->runId ??= (string) Str::uuid7();
    }

    public function driver(): WebDriver
    {
        $driver = $this->container->make(BotRegistrar::class)->connection($this->connectionName());

        return $driver instanceof WebDriver
            ? $driver
            : throw new ShouldNotHappenException("Connection [{$this->connectionName()}] is not a web connection.");
    }

    public function thread(): Thread
    {
        return $this->driver()->thread($this->participant(), $this->threadId(), $this->bot()->name());
    }

    public function chat(): Chat
    {
        return AgentUserInteraction::chat([
            ...$this->safe()->only(['messages', 'resume']),
            'threadId' => $this->threadId(),
            'runId' => $this->runId(),
        ]);
    }

    protected function failedAuthorization(): never
    {
        throw new AuthenticationException;
    }
}
