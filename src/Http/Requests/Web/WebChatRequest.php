<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Http\Requests\Web\Concerns\InteractsWithWebChat;
use Laravel\Converse\User;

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

    public function threadId(): string
    {
        return $this->threadId ??= $this->string('threadId')->toString() ?: (string) Str::uuid7();
    }

    public function runId(): string
    {
        return $this->runId ??= (string) Str::uuid7();
    }

    public function message(): Message
    {
        $participant = $this->participant();

        return new Message(
            thread: $this->thread(),
            text: (string) $this->chat()->message()?->content,
            user: new User((string) $participant->getAuthIdentifier()),
            sentAt: Date::now()->toDateTimeImmutable(),
            isDirectMessage: true,
            id: data_get(Arr::last($this->safe()->array('messages')), 'id'),
        );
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
