<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Http\Requests\Web\Concerns\InteractsWithWebChat;

class WebChatRequest extends FormRequest
{
    use InteractsWithWebChat;

    protected ?string $threadId = null;

    protected ?string $runId = null;

    protected ?Chat $chat = null;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'threadId' => ['nullable', 'string', 'regex:/^'.WebDriver::ID_PATTERN.'\z/'],
            'messages' => ['required_without:resume', 'array'],
            'messages.*' => ['array'],
            'messages.*.id' => ['nullable', 'string', 'regex:/^'.WebDriver::ID_PATTERN.'\z/'],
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

    public function threadId(): string
    {
        return $this->threadId ??= $this->requestedThreadId() ?? (string) Str::uuid7();
    }

    protected function requestedThreadId(): ?string
    {
        if (! $this->filled('threadId')) {
            return null;
        }

        return $this->string('threadId')->toString();
    }

    public function runId(): string
    {
        return $this->runId ??= (string) Str::uuid7();
    }

    public function messageId(): ?string
    {
        return $this->safe()->collect('messages')->pluck('id')->last();
    }

    public function chat(): Chat
    {
        return $this->chat ??= AgentUserInteraction::chat($this->chatInput());
    }

    /**
     * @return array<string, mixed>
     */
    public function chatInput(): array
    {
        return [
            ...$this->safe()->only(['messages', 'resume']),
            'threadId' => $this->threadId(),
            'runId' => $this->runId(),
        ];
    }
}
