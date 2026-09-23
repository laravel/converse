<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Illuminate\Foundation\Http\FormRequest;
use Laravel\Converse\Http\Requests\Web\Concerns\InteractsWithWebChat;

class WebChatStreamRequest extends FormRequest
{
    use InteractsWithWebChat;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'run' => ['nullable', 'string', 'max:64'],
            'after' => ['nullable', 'integer'],
            'follow' => ['nullable', 'boolean'],
        ];
    }

    public function threadId(): string
    {
        return (string) $this->route('thread');
    }

    public function runId(): ?string
    {
        return $this->filled('run') ? $this->string('run')->toString() : null;
    }

    public function lastSequence(): int
    {
        return $this->integer('after', -1);
    }

    public function following(): bool
    {
        return $this->boolean('follow', true);
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('after') && $this->hasHeader('Last-Event-ID')) {
            $this->merge(['after' => $this->header('Last-Event-ID')]);
        }
    }
}
