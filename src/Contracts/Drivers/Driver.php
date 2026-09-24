<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Illuminate\Http\Request;
use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

interface Driver
{
    public function connection(): string;

    public function platform(): string;

    public function verify(Request $request): bool;

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command>
     */
    public function events(array $payload): iterable;

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage;

    public function requestApproval(Thread $thread, Approval $approval): SentMessage;

    /**
     * @param  array<string, bool>  $decisions
     */
    public function resolveApproval(Thread $thread, SentMessage $request, array $decisions): SentMessage;

    public function mention(User|string $user): string;
}
