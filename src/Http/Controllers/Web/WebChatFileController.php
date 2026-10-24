<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Attachments\StagingDirectory;
use Laravel\Converse\Http\Requests\Web\WebChatFileRequest;
use Laravel\Converse\Thread;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WebChatFileController
{
    public function __invoke(WebChatFileRequest $request): StreamedResponse
    {
        $path = $request->filePath();
        $storage = Storage::disk(Attachment::defaultDisk());

        abort_unless($this->belongsTo($request->thread(), $path) && $storage->exists($path), 404);

        $mimeType = $storage->mimeType($path) ?: Attachment::DEFAULT_MIME_TYPE;

        return $storage->response($path, $request->fileName(), [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ], $this->disposition($mimeType));
    }

    protected function belongsTo(Thread $thread, string $path): bool
    {
        return Str::startsWith($path, StagingDirectory::forThread($thread).'/') && ! Str::contains($path, '..');
    }

    protected function disposition(string $mimeType): string
    {
        return Str::startsWith($mimeType, ['image/', 'audio/', 'video/']) ? 'inline' : 'attachment';
    }
}
