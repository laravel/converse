<?php

declare(strict_types=1);

namespace Workbench\App\Bots;

use Illuminate\Support\LazyCollection;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Throwable;
use Workbench\App\Ai\KnowledgeAgent;

class KnowledgeBot implements HandlesActions, HandlesCommands, HandlesDirectMessages, HandlesFallback, HandlesMentions, HandlesMessages, HandlesReactions, HandlesSubscribedMessages
{
    public function handleCommand(Command $command): void
    {
        $thread = $command->thread();

        match ($command->name()) {
            'start', 'help' => $thread->send($this->help()),
            'ping' => $thread->send('pong'),
            'docs' => $this->docs($command),
            'card' => $this->card($thread),
            'cta' => $this->cta($thread),
            'location' => $this->location($thread),
            'contact' => $this->contact($thread),
            'sticker' => $this->sticker($thread),
            'raw' => $this->rawCard($thread),
            'markdown' => $this->markdown($thread),
            'lifecycle' => $this->lifecycle($thread),
            'emoji' => $this->emoji($thread),
            'meta' => $this->meta($thread),
            'subscribe' => $this->subscribe($thread),
            'unsubscribe' => $this->unsubscribe($thread),
            'typing' => $this->typing($thread),
            'whoami' => $this->whoami($command),
            'channel' => $this->channel($thread),
            'history' => $this->history($thread),
            'ephemeral' => $thread->sendEphemeral('Only you can see this. Telegram falls back to a direct message.'),
            'dm' => $this->directMessage($command),
            'event' => $this->event($command),
            default => $thread->send("Unknown command [/{$command->name()}]. Try /help."),
        };
    }

    public function handleAction(Action $action): void
    {
        $thread = $action->thread();

        match ($action->actionId()) {
            'demo-approve' => $thread->send("Approved. The button carried the value [{$action->value()}], and the card was message [{$action->messageId()}]."),
            'demo-deny' => $thread->send('Denied. Buttons may omit a value entirely.'),
            default => $thread->send("Unhandled action [{$action->actionId()}]."),
        };
    }

    public function handleReaction(Reaction $reaction): void
    {
        $description = $reaction->isAdded() ? 'added' : 'removed';

        $reaction->thread()->send($reaction->is(Emoji::ThumbsUp)
            ? "You {$description} a thumbs up, matched across platform emoji formats."
            : "You {$description} [{$reaction->emoji()}] on message [{$reaction->messageId()}].");
    }

    public function handleMention(Message $message): void
    {
        $thread = $message->thread();

        $thread->subscribe();

        $thread->send("You mentioned me, so this thread is now subscribed. Say anything to continue, or send /unsubscribe.\n\nYou said: {$message->text()}");
    }

    public function handleSubscribedMessage(Message $message): void
    {
        $message->thread()->send($this->describeBatch($message, 'subscribed thread'));
    }

    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send($this->describeBatch($message, 'direct message'));
    }

    public function handleMessage(Message $message): void
    {
        if (! str_starts_with(mb_strtolower($message->text()), 'converse')) {
            return;
        }

        $message->thread()->send('Unsubscribed threads only reach this handler when the text matches. Send /help for the full demo.');
    }

    public function handleFallback(BotEvent $event): void
    {
        $event->thread()->send('That event had no matching handler. Try /help.');
    }

    protected function help(): string
    {
        return implode("\n", [
            'KnowledgeBot answers Laravel documentation questions. Every command below exercises a documented Converse feature.',
            '',
            '/docs <query> - Search the Laravel ecosystem documentation over MCP',
            '/ping - Confirm the bot is online',
            '/card - Portable card with a subtitle, image, fields, and buttons',
            '/cta - Single link button as a WhatsApp CTA URL message',
            '/location - Raw WhatsApp location payload',
            '/contact - Raw WhatsApp contacts payload',
            '/sticker - Native WhatsApp sticker (512x512 WebP sticker asset)',
            '/raw - Card carrying a raw Slack payload with a portable fallback',
            '/markdown - Standard Markdown through each platform renderer',
            '/lifecycle - Send, react, edit, then delete one message',
            '/emoji - React using the Emoji enum and a custom shortcode',
            '/meta - Write, read, and forget thread meta',
            '/subscribe - Route later messages to the subscribed handler',
            '/unsubscribe - Stop routing them',
            '/typing - Show the platform typing indicator',
            '/whoami - User fields and mention syntax',
            '/channel - Channel info, channel meta, and a channel-root post',
            '/history - Thread history and users',
            '/ephemeral - Ephemeral reply, or a direct message fallback',
            '/dm - Open a direct message with you',
            '/event - Dump the normalized event object',
        ]);
    }

    protected function docs(Command $command): void
    {
        $thread = $command->thread();
        $query = trim($command->text());

        if ($query === '') {
            $thread->send('Search the Laravel documentation with `/docs queue retries`.');

            return;
        }

        $thread->updateStatus();

        $result = KnowledgeAgent::docs()->callTool(KnowledgeAgent::DOCS_TOOL, [
            'queries' => [$query],
            'token_limit' => 1500,
        ]);

        $thread->send(Markdown::make(mb_substr($result->text(), 0, 3500)));
    }

    protected function card(Thread $thread): void
    {
        $thread->send(
            Card::make('Refund request')
                ->withSubtitle('Review required')
                ->withChildren(
                    Image::make('https://laravel.com/img/logomark.min.svg', 'Laravel logomark'),
                    Text::make('**Order #1042** - $49.00 on the _Pro_ plan'),
                    Fields::make(
                        Field::make('Customer', 'Jane Doe'),
                        Field::make('Connection', $thread->connection()),
                        Field::make('Platform', $thread->platform()),
                    ),
                    Actions::make(
                        Button::make('demo-approve')->withLabel('Approve')->withValue('1042')->primary(),
                        Button::make('demo-deny')->withLabel('Deny')->danger(),
                    ),
                )
                ->withFallback('Refund request for order #1042'),
        );
    }

    protected function cta(Thread $thread): void
    {
        $thread->send(
            Card::make('Laravel documentation')
                ->withChildren(Text::make('Tap the button to open the docs in your browser.'))
                ->add(Actions::make(
                    LinkButton::make('Open docs', 'https://laravel.com/docs'),
                )),
        );
    }

    protected function location(Thread $thread): void
    {
        $thread->send(Card::make()->withRaw('whatsapp', [
            'type' => 'location',
            'location' => [
                'latitude' => 37.483847,
                'longitude' => -122.148736,
                'name' => 'Meta HQ',
                'address' => '1 Hacker Way, Menlo Park, CA',
            ],
        ]));
    }

    protected function contact(Thread $thread): void
    {
        $thread->send(Card::make()->withRaw('whatsapp', [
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
        ]));
    }

    protected function sticker(Thread $thread): void
    {
        $thread->send(Card::make()->withRaw('whatsapp', [
            'type' => 'sticker',
            'sticker' => [
                'link' => 'https://raw.githubusercontent.com/WhatsApp/stickers/main/Android/app/src/main/assets/1/01_Cuppy_smile.webp',
            ],
        ]));
    }

    protected function rawCard(Thread $thread): void
    {
        $thread->send(
            Card::make('Raw payload')
                ->withChildren(Text::make('Slack receives a raw Block Kit payload. Every other platform renders this portable card.'))
                ->withFallback('Raw payload demo')
                ->withRaw('slack', ['blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Raw Block Kit* bypasses portable rendering.']],
                ]]),
        );
    }

    protected function markdown(Thread $thread): void
    {
        $thread->send(Markdown::make(
            "**Deployment complete**\n\nSee the [release notes](https://github.com/laravel/converse/releases).\n\n- `composer test` passed\n- _No migrations required_",
        ));
    }

    protected function lifecycle(Thread $thread): void
    {
        $sent = $thread->send('Working on it...');
        $steps = ['sent'];

        if ($thread->supports(Capability::AddReaction)) {
            $sent->addReaction(Emoji::Eyes);

            $steps[] = 'reacted to';
        }

        if ($thread->supports(Capability::EditMessage)) {
            $sent->edit('All done! Deleting this message next.');

            $steps[] = 'edited';
        }

        if ($thread->supports(Capability::DeleteMessage)) {
            $sent->delete();

            $steps[] = 'deleted';
        }

        $thread->send(sprintf(
            'That message was %s on this platform. Its platform id was [%s].',
            implode(', ', $steps),
            $sent->id(),
        ));
    }

    protected function emoji(Thread $thread): void
    {
        if (! $thread->supports(Capability::AddReaction)) {
            $thread->send('This platform does not accept reactions.');

            return;
        }

        $sent = $thread->send('React target. Add a thumbs up to trigger the reaction handler.');

        $sent->addReaction(Emoji::Rocket);

        try {
            $sent->addReaction(':unicorn_face:');
        } catch (Throwable) {
            $thread->send('Skipped [:unicorn_face:] — WhatsApp only accepts real unicode emoji or Converse Emoji shortcodes.');
        }

        $thread->send(sprintf(
            'Slack sees [%s] and Telegram sees [%s].',
            Emoji::Rocket->shortcodes()[0],
            Emoji::Rocket->value,
        ));

        $sent->removeReaction(Emoji::Rocket);
    }

    protected function meta(Thread $thread): void
    {
        $thread->putMeta('step', 'awaiting-order-number');
        $thread->putMeta('attempts', ((int) $thread->meta('attempts', 0)) + 1);

        $thread->send(sprintf(
            "step: %s\nattempts: %d\nall meta: %s",
            (string) $thread->meta('step'),
            (int) $thread->meta('attempts'),
            json_encode($thread->meta()),
        ));

        $thread->forgetMeta('step');

        $thread->send('Forgot [step]. The attempt counter persists until the thread is deleted.');
    }

    protected function subscribe(Thread $thread): void
    {
        $thread->subscribe();

        $thread->send('Subscribed. Every message here now reaches the subscribed handler.');
    }

    protected function unsubscribe(Thread $thread): void
    {
        $thread->unsubscribe();

        $thread->send(sprintf('Unsubscribed. isSubscribed() now reports [%s].', $thread->isSubscribed() ? 'true' : 'false'));
    }

    protected function typing(Thread $thread): void
    {
        $thread->updateStatus();

        $thread->send('The typing indicator ran until this message arrived.');
    }

    protected function whoami(Command $command): void
    {
        $thread = $command->thread();
        $user = $command->user();

        $thread->send(implode("\n", [
            'id: '.$user->id(),
            'name: '.($user->name() ?? 'unknown'),
            'username: '.($user->username() ?? 'unknown'),
            'isBot: '.($user->isBot() ? 'true' : 'false'),
            'isSelf: '.($user->isSelf() ? 'true' : 'false'),
            'mention: '.$thread->mention($user),
            'direct message: '.($thread->isDirectMessage() ? 'true' : 'false'),
        ]));
    }

    protected function channel(Thread $thread): void
    {
        $channel = $thread->forChannel();

        $channel->putMeta('last-command', 'channel');

        $info = $channel->channel();

        $channel->send(implode("\n", [
            'Posted at the channel root, outside this thread.',
            'channel id: '.$info->id(),
            'name: '.($info->name() ?? 'unavailable'),
            'members: '.($info->memberCount() ?? 'unavailable'),
            'direct message: '.($info->isDirectMessage() ? 'true' : 'false'),
            'channel meta is isolated from thread meta: '.json_encode($channel->meta()),
        ]));
    }

    protected function history(Thread $thread): void
    {
        $recent = LazyCollection::make($thread->messages())->take(5)->map(
            fn (Message $message): string => "- {$message->user()->id()}: {$message->text()}",
        )->implode("\n");

        $users = collect($thread->users())->map(fn (User $user): string => $user->id())->implode(', ');

        $thread->send("Five most recent messages:\n{$recent}\n\nUsers: {$users}");
    }

    protected function directMessage(Command $command): void
    {
        $thread = $command->thread();

        if (! $thread->supports(Capability::OpenDirectMessage)) {
            $thread->send('This platform does not support opening direct messages.');

            return;
        }

        Converse::bot('knowledge')
            ->directMessage($command->thread()->connection(), $command->user())
            ->send('This arrived as a direct message opened from your user record.');
    }

    protected function event(Command $command): void
    {
        $command->thread()->send(sprintf(
            "command: %s\ntext: %s\nevent id: %s\nthread: %s\nrestored: %s",
            $command->name(),
            $command->text() === '' ? '(none)' : $command->text(),
            $command->eventId() ?? 'none',
            (string) $command->thread(),
            (string) Thread::decode((string) $command->thread()),
        ));
    }

    protected function describeBatch(Message $message, string $route): string
    {
        $batch = $message->batch();

        $lines = [
            "Routed through the {$route} handler.",
            'text: '.($message->text() === '' ? '(none)' : $message->text()),
            'edited: '.($message->isEdited() ? 'yes, at '.$message->editedAt()?->format('c') : 'no'),
            'attachments: '.$message->attachments()->count(),
            'unavailable attachments: '.$message->unavailableAttachments()->count(),
        ];

        foreach ($message->attachments() as $attachment) {
            $lines[] = sprintf(
                '- %s id=%s mime=%s stored=%s',
                $attachment->type()->value,
                $attachment->id() ?? 'none',
                $attachment->mimeType(),
                $attachment->isStored() ? 'yes' : 'no',
            );
        }

        foreach ($message->unavailableAttachments() as $attachment) {
            $lines[] = sprintf(
                '- unavailable %s: %s',
                $attachment->type()->value,
                $attachment->unavailable() ?? 'unknown reason',
            );
        }

        if ($batch->count() > 1) {
            $lines[] = sprintf('Queued %d messages into this turn: %s', $batch->count(), $batch->map(fn (Message $queued): string => $queued->text())->implode(' | '));
        }

        return implode("\n", $lines);
    }
}
