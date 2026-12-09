<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\WhatsApp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Thread;

#[Strict]
class SendContact implements Approvable, Tool
{
    use InteractsWithAgentContext;
    use InteractsWithApprovals;

    public function description(): string
    {
        return 'Share a WhatsApp contact card with a display name and one or more phone numbers. Only available on WhatsApp connections.';
    }

    public function shouldRegister(Thread $thread): bool
    {
        return $thread->platform() === 'whatsapp';
    }

    public function handle(Request $request): string
    {
        $request->validate([
            'formatted_name' => ['required', 'string', 'max:256'],
            'first_name' => ['nullable', 'string', 'max:256'],
            'last_name' => ['nullable', 'string', 'max:256'],
            'phones' => ['required', 'array', 'min:1', 'max:20'],
            'phones.*.phone' => ['required', 'string', 'max:64'],
            'phones.*.type' => ['nullable', 'string', 'max:32'],
        ]);

        $thread = $this->thread();

        if ($thread->platform() !== 'whatsapp') {
            return 'WhatsApp contact messages are only available on WhatsApp connections.';
        }

        $name = array_filter([
            'formatted_name' => $request->string('formatted_name')->value(),
            'first_name' => $request->string('first_name')->value() ?: null,
            'last_name' => $request->string('last_name')->value() ?: null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        $phones = collect($request->array('phones'))
            ->map(fn (array $phone): array => array_filter([
                'phone' => (string) ($phone['phone'] ?? ''),
                'type' => isset($phone['type']) && $phone['type'] !== '' ? (string) $phone['type'] : null,
            ], fn (mixed $value): bool => $value !== null))
            ->values()
            ->all();

        $message = $thread->send(Card::make()->withRaw('whatsapp', [
            'type' => 'contacts',
            'contacts' => [[
                'name' => $name,
                'phones' => $phones,
            ]],
        ]));

        return "Contact message [{$message->id()}] sent.";
    }

    public function schema(JsonSchema $schema): array
    {
        $phone = $schema->object([
            'phone' => $schema->string()->description('Phone number in a format WhatsApp accepts, including country code when known.')->required(),
            'type' => $schema->string()->description('Optional phone type such as CELL, HOME, or WORK.')->nullable()->required(),
        ]);

        return [
            'formatted_name' => $schema->string()->description('Full display name for the contact card.')->required(),
            'first_name' => $schema->string()->description('Optional given name.')->nullable()->required(),
            'last_name' => $schema->string()->description('Optional family name.')->nullable()->required(),
            'phones' => $schema->array()->items($phone)->description('One or more phone numbers for the contact.')->required(),
        ];
    }
}
