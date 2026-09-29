<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('reports the channel it can describe when the platform lookup fails', function (): void {
    bindConnection(new UnreachableChannelDriver(['name' => 'unreachable']), 'unreachable');

    app(ThreadContext::class)->for(new Thread('unreachable', 'channel-1', 'thread-1'), function (): void {
        expect(json_decode(new GetChannel()->handle(new ToolRequest), true))->toBe([
            'platform' => 'unreachable',
            'id' => 'channel-1',
            'is_direct_message' => false,
        ]);
    });
});

class UnreachableChannelDriver extends Driver implements SupportsGetChannels
{
    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($thread, 'M1');
    }

    public function getChannel(Channel $channel): Channel
    {
        throw new DriverException('channel_not_found');
    }
}
