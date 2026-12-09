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
class SendSticker implements Approvable, Tool
{
    use InteractsWithAgentContext;
    use InteractsWithApprovals;

    public function description(): string
    {
        return 'Send a native WhatsApp sticker by public HTTPS link or uploaded media id. The asset must be a sticker-format WebP (512x512, static <=100KB or animated <=500KB). Ordinary photo WebP links are rejected. Prefer an uploaded media id when you have one. Only available on WhatsApp connections.';
    }

    public function shouldRegister(Thread $thread): bool
    {
        return $thread->platform() === 'whatsapp';
    }

    public function handle(Request $request): string
    {
        $request->validate([
            'link' => ['nullable', 'url', 'max:2048', 'required_without:id'],
            'id' => ['nullable', 'string', 'max:255', 'required_without:link'],
        ]);

        $thread = $this->thread();

        if ($thread->platform() !== 'whatsapp') {
            return 'WhatsApp sticker messages are only available on WhatsApp connections.';
        }

        $sticker = [];

        if (($link = $request->string('link')->value()) !== '') {
            $sticker['link'] = $link;
        }

        if (($id = $request->string('id')->value()) !== '') {
            $sticker['id'] = $id;
        }

        $message = $thread->send(Card::make()->withRaw('whatsapp', [
            'type' => 'sticker',
            'sticker' => $sticker,
        ]));

        return "Sticker message [{$message->id()}] sent.";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'link' => $schema->string()->description('Public HTTPS URL of a 512x512 sticker-format WebP. Pass null when using id.')->nullable()->required(),
            'id' => $schema->string()->description('WhatsApp media id of an uploaded sticker WebP. Pass null when using link.')->nullable()->required(),
        ];
    }
}
