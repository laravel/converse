<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Inertia\Inertia;
use Inertia\PropertyContext;
use Inertia\ProvidesInertiaProperty;
use Inertia\ScrollMetadata;
use Inertia\ScrollProp;
use Laravel\Converse\Thread;

class InertiaChatProps extends ChatProps implements ProvidesInertiaProperty
{
    /**
     * @return array{threadId: string, offset?: int, endpoint: string, streamEndpoint: string, messages: ScrollProp<mixed>, interrupts?: list<array<string, mixed>>, transcriptPath: string, capabilities: array<string, bool>}
     */
    public function toInertiaProperty(PropertyContext $prop): array
    {
        $pageName = str_replace('.', '_', $prop->key).'_cursor';
        $cursor = $this->requestedCursor($prop->request, $pageName);

        if ($cursor instanceof Cursor) {
            return $this->olderPage($cursor, $pageName, "{$prop->key}.messages");
        }

        return $this->payload($this->scroll($this->snapshot(), $pageName), "{$prop->key}.messages");
    }

    /**
     * @return array{threadId: string, endpoint: string, streamEndpoint: string, messages: ScrollProp<mixed>, transcriptPath: string, capabilities: array<string, bool>}
     */
    protected function olderPage(Cursor $cursor, string $pageName, string $transcriptPath): array
    {
        $thread = $this->cursorThread($cursor);

        return [
            'threadId' => (string) $thread->id(),
            'endpoint' => $this->driver->url($this->bot),
            'streamEndpoint' => $this->driver->streamUrl($this->bot),
            'messages' => $this->scroll($this->transcript->page($thread, $this->perPage, $cursor), $pageName, $cursor),
            'transcriptPath' => $transcriptPath,
            'capabilities' => $this->capabilities(),
        ];
    }

    /**
     * @param  array{messages: list<array<string, mixed>>, nextCursor: Cursor|null}  $page
     * @return ScrollProp<mixed>
     */
    protected function scroll(array $page, string $pageName, ?Cursor $cursor = null): ScrollProp
    {
        return Inertia::scroll(
            fn (): array => ['data' => array_reverse($page['messages'])],
            metadata: new ScrollMetadata($pageName, null, $page['nextCursor']?->encode(), $cursor?->encode() ?? 1),
        );
    }

    protected function cursorThread(Cursor $cursor): Thread
    {
        $threadId = $cursor->toArray()['thread'] ?? null;

        if (! is_string($threadId) || preg_match('/^'.WebDriver::ID_PATTERN.'\z/', $threadId) !== 1) {
            return $this->thread;
        }

        return $this->thread->withId($threadId);
    }

    protected function requestedCursor(Request $request, string $pageName): ?Cursor
    {
        $cursor = $request->input($pageName);

        return is_string($cursor) ? Cursor::fromEncoded($cursor) : null;
    }
}
