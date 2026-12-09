<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\WhatsApp\SendLocation;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('sends a WhatsApp location pin on the active thread', function (): void {
    $driver = new class(['name' => 'whatsapp', 'driver' => 'whatsapp']) extends BareReactingDriver
    {
        /** @var list<Card|Markdown|string> */
        public array $sent = [];

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            $this->sent[] = $content;

            return new SentMessage($thread, 'wamid.location');
        }
    };

    bindConnection($driver, 'whatsapp');
    $context = app(ThreadContext::class);
    $thread = new Thread('whatsapp', '16505551234', directMessage: true);

    $context->for($thread, function (): void {
        expect(new SendLocation()->handle(new Request([
            'latitude' => 37.483847,
            'longitude' => -122.148736,
            'name' => 'Meta HQ',
            'address' => '1 Hacker Way, Menlo Park, CA',
        ])))->toBe('Location message [wamid.location] sent.');
    });

    expect($driver->sent[0])->toBeInstanceOf(Card::class)
        ->and($driver->sent[0]->raw()['whatsapp'])->toBe([
            'type' => 'location',
            'location' => [
                'latitude' => 37.483847,
                'longitude' => -122.148736,
                'name' => 'Meta HQ',
                'address' => '1 Hacker Way, Menlo Park, CA',
            ],
        ]);
});

it('rejects a missing latitude', function (): void {
    new SendLocation()->handle(new Request(['longitude' => -122.14]));
})->throws(ValidationException::class, 'The latitude field is required.');

it('reports a non-WhatsApp platform instead of throwing', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);

    $context->for(new Thread('fake', 'channel-1', 'thread-1'), function (): void {
        expect(new SendLocation()->handle(new Request([
            'latitude' => 1.0,
            'longitude' => 2.0,
        ])))->toBe('WhatsApp location messages are only available on WhatsApp connections.');
    });
});
