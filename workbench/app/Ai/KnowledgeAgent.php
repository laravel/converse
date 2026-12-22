<?php

declare(strict_types=1);

namespace Workbench\App\Ai;

use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsConcern;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Promptable;
use Laravel\Converse\Ai\Tools\AddReaction;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\WhatsApp\SendContact;
use Laravel\Converse\Ai\Tools\WhatsApp\SendLocation;
use Laravel\Converse\Ai\Tools\WhatsApp\SendSticker;
use Laravel\Converse\Facades\Converse;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Primitives\Tool;
use Laravel\Mcp\WebClient;

class KnowledgeAgent implements Agent, HasTools, RemembersConversations
{
    use Promptable;
    use RemembersConversationsConcern;

    public const string DOCS_SERVER = 'https://boost.laravel.com/mcp';

    public const string DOCS_TOOL = 'search-docs-tool';

    public const string CACHE_KEY = 'workbench:knowledge-bot:docs-tools';

    public static function docs(): WebClient
    {
        return Client::web(static::DOCS_SERVER);
    }

    public function instructions(): string
    {
        return implode(' ', [
            'You are KnowledgeBot, a Laravel documentation assistant.',
            'Always search the Laravel documentation before answering a Laravel ecosystem question, and ground your answer in what the search returns rather than memory.',
            'Pass several phrasings at once when a term is ambiguous, and narrow by package when you know it.',
            'Quote the relevant code samples and keep answers short enough for a chat message.',
            'Say plainly when the documentation does not cover something. Mention that /help lists the handler-driven demo commands.',
            'On WhatsApp you may share a location pin, contact card, or sticker with the WhatsApp tools when that helps the user.',
            'For stickers, only use assets you were given: Cuppy smile at https://raw.githubusercontent.com/WhatsApp/stickers/main/Android/app/src/main/assets/1/01_Cuppy_smile.webp. Do not invent sticker URLs.',
        ]);
    }

    public function tools(): iterable
    {
        $client = static::docs();

        return [
            ...array_map(fn (array $payload): Tool => Tool::from($client, $payload), static::discover()),
            ...Converse::tools()->threadContext(),
            new SendMessage()->withoutApproval(),
            new AddReaction()->withoutApproval(),
            new SendLocation()->withoutApproval(),
            new SendContact()->withoutApproval(),
            new SendSticker()->withoutApproval(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function discover(): array
    {
        return Cache::remember(static::CACHE_KEY, now()->addHour(), fn (): array => static::docs()
            ->tools()
            ->map(fn (Tool $tool): array => [
                'name' => $tool->name,
                'title' => $tool->title,
                'description' => $tool->description,
                'inputSchema' => $tool->inputSchema,
                'outputSchema' => $tool->outputSchema,
                'annotations' => $tool->annotations,
                '_meta' => $tool->meta,
            ])
            ->values()
            ->all());
    }
}
