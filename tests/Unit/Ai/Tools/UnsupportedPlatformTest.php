<?php

declare(strict_types=1);

use Illuminate\Http\Request as HttpRequest;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\AddReaction;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DownloadAttachment;
use Laravel\Converse\Ai\Tools\EditCard;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Ai\Tools\WhatsApp\SendContact;
use Laravel\Converse\Ai\Tools\WhatsApp\SendLocation;
use Laravel\Converse\Ai\Tools\WhatsApp\SendSticker;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('reports unsupported platform capabilities instead of throwing', function (string $tool, array $arguments, string $expected): void {
    $context = app(ThreadContext::class);
    bindConnection(new BareToolDriver(['name' => 'bare']), 'bare');
    $thread = new Thread('bare', 'C1', 'T1');

    $context->for($thread, function () use ($tool, $arguments, $expected): void {
        expect(new $tool()->handle(new Request($arguments)))->toBe($expected);
    });
})->with([
    [DeleteMessage::class, ['message_id' => 'M1'], 'The [bare] connection does not support deleting messages.'],
    [EditMessage::class, ['message_id' => 'M1', 'text' => 'Updated'], 'The [bare] connection does not support editing messages.'],
    [EditCard::class, ['message_id' => 'M1', 'elements' => [['type' => 'text', 'text' => 'Updated']]], 'The [bare] connection does not support editing messages.'],
    [AddReaction::class, ['message_id' => 'M1', 'emoji' => 'thumbsup'], 'The [bare] connection does not support adding reactions.'],
    [RemoveReaction::class, ['message_id' => 'M1', 'emoji' => 'thumbsup'], 'The [bare] connection does not support removing reactions.'],
    [DownloadAttachment::class, ['attachment_id' => 'F1'], 'The [bare] connection does not support receiving attachments.'],
    [UpdateStatus::class, ['status' => 'Working'], 'The [bare] connection does not support typing indicators.'],
    [SendEphemeralMessage::class, ['text' => 'Only for you'], 'The [bare] connection does not support ephemeral messages.'],
    [SendLocation::class, ['latitude' => 1.0, 'longitude' => 2.0], 'WhatsApp location messages are only available on WhatsApp connections.'],
    [SendContact::class, ['formatted_name' => 'Taylor', 'phones' => [['phone' => '+1 555 0100']]], 'WhatsApp contact messages are only available on WhatsApp connections.'],
    [SendSticker::class, ['link' => 'https://example.com/sticker.webp'], 'WhatsApp sticker messages are only available on WhatsApp connections.'],
]);

class BareToolDriver extends Driver
{
    public function verify(HttpRequest $request): bool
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
}
