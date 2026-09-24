<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class SendAttachmentAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $driver = $this->driverFor($thread, SupportsSendAttachments::class, Capability::SendAttachment);

        $sent = $this->context->for($thread, fn (): SentMessage => $driver->sendAttachment($thread, $attachment, $caption));

        $this->conversations->storeBotMessage($thread->bot(), $sent, $this->textFor($caption ?? $attachment->label()), collect([$attachment]));

        return $sent;
    }
}
