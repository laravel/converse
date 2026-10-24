<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Illuminate\Foundation\Http\FormRequest;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Http\Requests\Web\Concerns\InteractsWithWebChat;

class WebChatFileRequest extends FormRequest
{
    use InteractsWithWebChat {
        authorize as authorizeChat;
    }

    public function authorize(BotRegistrar $registrar): bool
    {
        abort_unless($this->hasValidRelativeSignature(), 404);

        return $this->authorizeChat($registrar);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'path' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function filePath(): string
    {
        return $this->string('path')->toString();
    }

    public function fileName(): ?string
    {
        return $this->filled('name') ? $this->string('name')->toString() : null;
    }
}
