<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Requests\Web;

use Closure;
use finfo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Converse\Attachment;
use Laravel\Converse\Attachments\UploadPolicy;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Http\Requests\Web\Concerns\InteractsWithWebChat;

class WebChatRequest extends FormRequest
{
    use InteractsWithWebChat;

    protected ?string $threadId = null;

    protected ?string $runId = null;

    protected ?Chat $chat = null;

    /**
     * @return array<string, array<int, string|Closure>>
     */
    public function rules(): array
    {
        $policy = UploadPolicy::fromConfig();
        $content = $this->newestContentKey();

        return [
            'threadId' => ['nullable', 'string', 'regex:/^'.WebDriver::ID_PATTERN.'\z/'],
            'messages' => ['required_without:resume', 'array'],
            'messages.*' => ['array'],
            'messages.*.id' => ['nullable', 'string', 'regex:/^'.WebDriver::ID_PATTERN.'\z/'],
            'messages.*.role' => ['required', 'string'],
            $content => ['nullable'],
            "{$content}.*" => ['array'],
            "{$content}.*.type" => ['required', 'in:text,image,audio,video,document'],
            "{$content}.*.text" => ["required_if:{$content}.*.type,text", 'string'],
            "{$content}.*.source" => ["required_unless:{$content}.*.type,text", 'array'],
            "{$content}.*.source.type" => ["required_unless:{$content}.*.type,text", 'in:data'],
            "{$content}.*.source.value" => ['bail', "required_unless:{$content}.*.type,text", 'string', 'max:'.intdiv($policy->maxBytes() + 2, 3) * 4, $this->attachmentContents($policy)],
            "{$content}.*.source.mimeType" => ["required_unless:{$content}.*.type,text", 'string', $this->allowedMimeType($policy)],
            "{$content}.*.metadata" => ['nullable', 'array'],
            'files' => ['nullable', 'array', 'prohibits:resume'],
            'files.*' => ['bail', 'file', $this->allowedUpload($policy)],
            'resume' => ['nullable', 'array'],
            'resume.*' => ['array'],
            'resume.*.interruptId' => ['required', 'string', 'max:255'],
            'resume.*.status' => ['nullable'],
            'resume.*.payload' => ['nullable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            $this->newestContentKey().'.*.source.value.max' => $this->tooLarge(UploadPolicy::fromConfig()),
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
            function (Validator $validator): void {
                foreach ($this->misplacedFiles() as $key) {
                    $validator->errors()->add($key, 'Files may only be sent in the [files] field.');
                }
            },
            function (Validator $validator): void {
                $policy = UploadPolicy::fromConfig();

                if ($validator->errors()->isEmpty() && $this->fileCount() > $policy->maxFiles()) {
                    $validator->errors()->add('files', $this->tooManyFiles($policy));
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
        $id = $this->newestMessages()[0]['id'] ?? null;

        return is_string($id) ? $id : null;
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
            ...$this->safe()->only(['resume']),
            'messages' => array_map($this->withoutFiles(...), $this->newestMessages()),
            'threadId' => $this->threadId(),
            'runId' => $this->runId(),
        ];
    }

    protected function newestMessageKey(): int|string
    {
        $messages = $this->input('messages');

        return is_array($messages) ? array_key_last($messages) ?? 0 : 0;
    }

    protected function newestContentKey(): string
    {
        return 'messages.'.$this->newestMessageKey().'.content';
    }

    /**
     * @return list<mixed>
     */
    protected function newestMessages(): array
    {
        $messages = $this->safe()->array('messages');

        return array_key_exists($this->newestMessageKey(), $messages) ? [$messages[$this->newestMessageKey()]] : [];
    }

    protected function withoutFiles(mixed $message): mixed
    {
        if (! is_array($message) || ! is_array($message['content'] ?? null)) {
            return $message;
        }

        return [...$message, 'content' => collect($message['content'])->reject($this->isFilePart(...))->values()->all()];
    }

    /**
     * @return Collection<int, Attachment>
     */
    public function attachments(): Collection
    {
        return $this->sentParts()
            ->map($this->sentAttachment(...))
            ->filter()
            ->concat($this->uploads()->map($this->uploadedAttachment(...)))
            ->values();
    }

    /**
     * @return Collection<int, array<array-key, mixed>>
     */
    protected function sentParts(): Collection
    {
        if (! $this->chat()->message() instanceof UserMessage) {
            return collect();
        }

        $content = $this->newestMessages()[0]['content'] ?? null;

        return collect(is_array($content) ? $content : [])->filter($this->isFilePart(...))->values();
    }

    /**
     * @param  array<array-key, mixed>  $part
     */
    protected function sentAttachment(array $part): ?Attachment
    {
        $contents = base64_decode((string) data_get($part, 'source.value'), strict: true);
        $name = data_get($part, 'metadata.filename');

        if ($contents === false) {
            return null;
        }

        return $this->attachment($contents, Str::lower((string) data_get($part, 'source.mimeType')), is_string($name) ? $name : null);
    }

    protected function uploadedAttachment(UploadedFile $file): Attachment
    {
        return $this->attachment($file->get() ?: '', $file->getMimeType() ?? Attachment::DEFAULT_MIME_TYPE, $file->getClientOriginalName() ?: null);
    }

    protected function attachment(string $contents, string $mimeType, ?string $name): Attachment
    {
        return new Attachment(
            type: AttachmentType::fromMimeType($mimeType),
            mimeType: $mimeType,
            name: $name,
            size: strlen($contents),
            id: hash('sha256', $contents),
            contents: $contents,
        );
    }

    /**
     * @return list<string>
     */
    protected function misplacedFiles(): array
    {
        return array_map(strval(...), array_keys(Arr::dot(Arr::except($this->allFiles(), 'files'))));
    }

    protected function fileCount(): int
    {
        return $this->sentParts()->count() + $this->uploads()->count();
    }

    /**
     * @return Collection<int, UploadedFile>
     */
    protected function uploads(): Collection
    {
        return collect(Arr::wrap($this->file('files')))->values();
    }

    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    protected function allowedUpload(UploadPolicy $policy): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($policy): void {
            if (! $value instanceof UploadedFile) {
                return;
            }

            if (! $policy->permits((int) $value->getSize())) {
                $fail($this->tooLarge($policy));
            } elseif (! $policy->allows($value->getMimeType())) {
                $fail('The attachment type is not allowed.');
            }
        };
    }

    protected function isFilePart(mixed $part): bool
    {
        return ! is_array($part) || ($part['type'] ?? null) !== 'text';
    }

    protected function tooLarge(UploadPolicy $policy): string
    {
        return 'The attachment may not be larger than '.Number::fileSize($policy->maxBytes()).'.';
    }

    protected function tooManyFiles(UploadPolicy $policy): string
    {
        return 'The turn may carry at most '.$policy->maxFiles().' '.Str::plural('attachment', $policy->maxFiles()).'.';
    }

    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    protected function allowedMimeType(UploadPolicy $policy): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($policy): void {
            $mimeType = is_string($value) ? $value : null;

            if (! $policy->allows($mimeType)) {
                $fail('The attachment type is not allowed.');
            } elseif (! $this->matchesPartType($attribute, '.source.mimeType', $mimeType)) {
                $fail('The attachment type does not match the kind of attachment.');
            }
        };
    }

    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    protected function attachmentContents(UploadPolicy $policy): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($policy): void {
            $contents = is_string($value) ? base64_decode($value, strict: true) : false;

            if ($contents === false) {
                $fail('The attachment is not valid base64.');

                return;
            }

            if (! $policy->permits(strlen($contents))) {
                $fail($this->tooLarge($policy));

                return;
            }

            $mimeType = new finfo(FILEINFO_MIME_TYPE)->buffer($contents) ?: null;

            if (! $policy->allows($mimeType) || ! $this->matchesPartType($attribute, '.source.value', $mimeType)) {
                $fail('The attachment contents are not an allowed type.');
            }
        };
    }

    protected function matchesPartType(string $attribute, string $suffix, ?string $mimeType): bool
    {
        $type = $this->input(Str::replaceLast($suffix, '.type', $attribute));

        if (! in_array($type, ['image', 'audio', 'video'], true)) {
            return true;
        }

        return Str::startsWith((string) $mimeType, $type.'/');
    }
}
