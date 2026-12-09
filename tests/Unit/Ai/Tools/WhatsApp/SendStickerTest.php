<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\WhatsApp\SendSticker;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('sends a WhatsApp sticker by public link', function (): void {
    $driver = new class(['name' => 'whatsapp', 'driver' => 'whatsapp']) extends BareReactingDriver
    {
        /** @var list<Card|Markdown|string> */
        public array $sent = [];

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            $this->sent[] = $content;

            return new SentMessage($thread, 'wamid.sticker');
        }
    };

    bindConnection($driver, 'whatsapp');
    $context = app(ThreadContext::class);
    $thread = new Thread('whatsapp', '16505551234', directMessage: true);

    $context->for($thread, function (): void {
        expect(new SendSticker()->handle(new Request([
            'link' => 'https://example.com/sticker.webp',
        ])))->toBe('Sticker message [wamid.sticker] sent.');
    });

    expect($driver->sent[0])->toBeInstanceOf(Card::class)
        ->and($driver->sent[0]->raw()['whatsapp'])->toBe([
            'type' => 'sticker',
            'sticker' => [
                'link' => 'https://example.com/sticker.webp',
            ],
        ]);
});

it('sends a WhatsApp sticker by media id', function (): void {
    $driver = new class(['name' => 'whatsapp', 'driver' => 'whatsapp']) extends BareReactingDriver
    {
        /** @var list<Card|Markdown|string> */
        public array $sent = [];

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            $this->sent[] = $content;

            return new SentMessage($thread, 'wamid.sticker-id');
        }
    };

    bindConnection($driver, 'whatsapp');
    $context = app(ThreadContext::class);
    $thread = new Thread('whatsapp', '16505551234', directMessage: true);

    $context->for($thread, function (): void {
        expect(new SendSticker()->handle(new Request([
            'id' => 'media-sticker-1',
        ])))->toBe('Sticker message [wamid.sticker-id] sent.');
    });

    expect($driver->sent[0]->raw()['whatsapp']['sticker'])->toBe([
        'id' => 'media-sticker-1',
    ]);
});

it('rejects a sticker without a link or id', function (): void {
    new SendSticker()->handle(new Request([]));
})->throws(ValidationException::class);

it('reports a non-WhatsApp platform instead of throwing', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);

    $context->for(new Thread('fake', 'channel-1', 'thread-1'), function (): void {
        expect(new SendSticker()->handle(new Request([
            'link' => 'https://example.com/sticker.webp',
        ])))->toBe('WhatsApp sticker messages are only available on WhatsApp connections.');
    });
});
