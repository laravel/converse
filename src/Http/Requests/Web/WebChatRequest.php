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
use Laravel\Ai\Contracts\Files\StorableFile;
use Laravel\Ai\Files\File;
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

        return [
            'threadId' => ['nullable', 'string', 'regex:/^'.WebDriver::ID_PATTERN.'\z/'],
            'messages' => ['required_without:resume', 'array'],
            'messages.*' => ['array'],
            'messages.*.id' => ['nullable', 'string', 'regex:/^'.WebDriver::ID_PATTERN.'\z/'],
            'messages.*.role' => ['required', 'string'],
            'messages.*.content' => ['nullable'],
            'messages.*.content.*' => ['array'],
            'messages.*.content.*.type' => ['required', 'in:text,image,audio,video,document'],
            'messages.*.content.*.text' => ['required_if:messages.*.content.*.type,text', 'string'],
            'messages.*.content.*.source' => ['required_unless:messages.*.content.*.type,text', 'array'],
            'messages.*.content.*.source.type' => ['required_unless:messages.*.content.*.type,text', 'in:data'],
            'messages.*.content.*.source.value' => ['bail', 'required_unless:messages.*.content.*.type,text', 'string', 'max:'.intdiv($policy->maxBytes() + 2, 3) * 4, $this->attachmentContents($policy)],
            'messages.*.content.*.source.mimeType' => ['required_unless:messages.*.content.*.type,text', 'string', $this->allowedMimeType($policy)],
            'messages.*.content.*.metadata' => ['nullable', 'array'],
            'files' => ['nullable', 'array'],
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
            'messages.*.content.*.source.value.max' => $this->tooLarge(UploadPolicy::fromConfig()),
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
        return $this->safe()->collect('messages')->pluck('id')->last();
    }

    public function chat(): Chat
    {
        return $this->chat ??= AgentUserInteraction::chat($this->chatInputWithFiles());
    }

    /**
     * @return array<string, mixed>
     */
    public function chatInput(): array
    {
        return [...$this->chatInputWithFiles(), 'messages' => array_map($this->withoutFiles(...), $this->newestMessages())];
    }

    /**
     * @return array<string, mixed>
     */
    protected function chatInputWithFiles(): array
    {
        return [
            ...$this->safe()->only(['resume']),
            'messages' => $this->newestMessages(),
            'threadId' => $this->threadId(),
            'runId' => $this->runId(),
        ];
    }

    /**
     * @return list<mixed>
     */
    protected function newestMessages(): array
    {
        return array_slice(array_values($this->safe()->array('messages')), -1);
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
        return $this->sentFiles()
            ->concat($this->uploadedFiles())
            ->values()
            ->map(fn (array $file): Attachment => new Attachment(
                type: AttachmentType::fromMimeType($file['mimeType']),
                mimeType: $file['mimeType'],
                name: $file['name'],
                size: strlen($file['contents']),
                id: hash('sha256', $file['contents']),
                contents: $file['contents'],
            ));
    }

    /**
     * @return Collection<int, array{contents: string, mimeType: string, name: ?string}>
     */
    protected function sentFiles(): Collection
    {
        return collect($this->chat()->message()->attachments ?? [])
            ->filter(fn (mixed $file): bool => $file instanceof File && $file instanceof StorableFile)
            ->map(fn (File&StorableFile $file): array => [
                'contents' => $file->content(),
                'mimeType' => $file->mimeType() ?? Attachment::DEFAULT_MIME_TYPE,
                'name' => $file->name(),
            ]);
    }

    /**
     * @return Collection<int, array{contents: string, mimeType: string, name: ?string}>
     */
    protected function uploadedFiles(): Collection
    {
        return $this->uploads()->map(fn (UploadedFile $file): array => [
            'contents' => $file->get() ?: '',
            'mimeType' => $file->getMimeType() ?? Attachment::DEFAULT_MIME_TYPE,
            'name' => $file->getClientOriginalName() ?: null,
        ]);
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
        return count($this->chat()->message()->attachments ?? []) + $this->uploads()->count();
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
