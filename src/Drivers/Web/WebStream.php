<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Laravel\Converse\Thread;

class WebStream
{
    public function __construct(protected string $channel = '') {}

    public function owns(Thread $thread): bool
    {
        return $this->channel !== '' && $this->channel === $thread->channel()->id();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function send(string $event, array $data): void
    {
        echo 'event: '.$event."\n".'data: '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
