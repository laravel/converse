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
            'offset' => ['nullable', 'integer', 'min:-1'],
            'follow' => ['nullable', 'boolean'],
        ];
    }

    public function offset(): int
    {
        return $this->integer('offset', -1);
    }

    public function following(): bool
    {
        return $this->boolean('follow', true);
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('offset') && $this->hasHeader('Last-Event-ID')) {
            $this->merge(['offset' => $this->header('Last-Event-ID')]);
        }
    }
}
