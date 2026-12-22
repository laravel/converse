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
class SendLocation implements Approvable, Tool
{
    use InteractsWithAgentContext;
    use InteractsWithApprovals;

    public function description(): string
    {
        return 'Share a WhatsApp location pin with latitude and longitude. Optional name and address appear on the pin. Only available on WhatsApp connections.';
    }

    public function shouldRegister(Thread $thread): bool
    {
        return $thread->platform() === 'whatsapp';
    }

    public function handle(Request $request): string
    {
        $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'name' => ['nullable', 'string', 'max:1000'],
            'address' => ['nullable', 'string', 'max:1000'],
        ]);

        $thread = $this->thread();

        if ($thread->platform() !== 'whatsapp') {
            return 'WhatsApp location messages are only available on WhatsApp connections.';
        }

        $location = [
            'latitude' => $request->float('latitude'),
            'longitude' => $request->float('longitude'),
        ];

        if (($name = $request->string('name')->value()) !== '') {
            $location['name'] = $name;
        }

        if (($address = $request->string('address')->value()) !== '') {
            $location['address'] = $address;
        }

        $message = $thread->send(Card::make()->withRaw('whatsapp', [
            'type' => 'location',
            'location' => $location,
        ]));

        return "Location message [{$message->id()}] sent.";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'latitude' => $schema->number()->min(-90)->max(90)->description('Latitude of the pin, from -90 to 90.')->required(),
            'longitude' => $schema->number()->min(-180)->max(180)->description('Longitude of the pin, from -180 to 180.')->required(),
            'name' => $schema->string()->description('Optional place name shown on the pin.')->nullable()->required(),
            'address' => $schema->string()->description('Optional street address shown on the pin.')->nullable()->required(),
        ];
    }
}
