<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\WhatsApp\SendContact;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('sends a WhatsApp contact card on the active thread', function (): void {
    $driver = new class(['name' => 'whatsapp', 'driver' => 'whatsapp']) extends BareReactingDriver
    {
        /** @var list<Card|Markdown|string> */
        public array $sent = [];

        public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
        {
            $this->sent[] = $content;

            return new SentMessage($thread, 'wamid.contact');
        }
    };

    bindConnection($driver, 'whatsapp');
    $context = app(ThreadContext::class);
    $thread = new Thread('whatsapp', '16505551234', directMessage: true);

    $context->for($thread, function (): void {
        expect(new SendContact()->handle(new Request([
            'formatted_name' => 'Taylor Otwell',
            'first_name' => 'Taylor',
            'phones' => [
                ['phone' => '+1 555 0100', 'type' => 'CELL'],
            ],
        ])))->toBe('Contact message [wamid.contact] sent.');
    });

    expect($driver->sent[0])->toBeInstanceOf(Card::class)
        ->and($driver->sent[0]->raw()['whatsapp'])->toBe([
            'type' => 'contacts',
            'contacts' => [[
                'name' => [
                    'formatted_name' => 'Taylor Otwell',
                    'first_name' => 'Taylor',
                ],
                'phones' => [[
                    'phone' => '+1 555 0100',
                    'type' => 'CELL',
                ]],
            ]],
        ]);
});

it('rejects a missing formatted name', function (): void {
    new SendContact()->handle(new Request([
        'phones' => [['phone' => '+1 555 0100']],
    ]));
})->throws(ValidationException::class, 'The formatted name field is required.');

it('reports a non-WhatsApp platform instead of throwing', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);

    $context->for(new Thread('fake', 'channel-1', 'thread-1'), function (): void {
        expect(new SendContact()->handle(new Request([
            'formatted_name' => 'Taylor Otwell',
            'phones' => [['phone' => '+1 555 0100']],
        ])))->toBe('WhatsApp contact messages are only available on WhatsApp connections.');
    });
});
