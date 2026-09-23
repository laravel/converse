<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Illuminate\Foundation\Http\FormRequest;
use Laravel\Converse\Http\Requests\Web\Concerns\InteractsWithWebChat;

class WebChatCancelRequest extends FormRequest
{
    use InteractsWithWebChat;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [];
    }

    public function threadId(): string
    {
        return (string) $this->route('thread');
    }

    public function runId(): string
    {
        return (string) $this->route('run');
    }
}
