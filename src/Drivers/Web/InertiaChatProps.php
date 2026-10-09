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

class InertiaChatProps extends ChatProps implements ProvidesInertiaProperty
{
    /**
     * @return array{threadId: string, offset: int, endpoint: string, streamEndpoint: string, messages: ScrollProp<mixed>, interrupts: list<array<string, mixed>>, transcriptPath: string, capabilities: array<string, bool>}
     */
    public function toInertiaProperty(PropertyContext $prop): array
    {
        $pageName = str_replace('.', '_', $prop->key).'_cursor';
        $cursor = $this->requestedCursor($prop->request, $pageName);
        $page = $cursor instanceof Cursor ? $this->transcript->page($this->thread, $this->perPage, $cursor) : $this->snapshot();

        return $this->payload(
            Inertia::scroll(
                fn (): array => ['data' => array_reverse($page['messages'])],
                metadata: new ScrollMetadata($pageName, null, $page['nextCursor']?->encode(), $cursor?->encode() ?? 1),
            ),
            "{$prop->key}.messages",
        );
    }

    protected function requestedCursor(Request $request, string $pageName): ?Cursor
    {
        $cursor = $request->input($pageName);

        return is_string($cursor) ? Cursor::fromEncoded($cursor) : null;
    }
}
