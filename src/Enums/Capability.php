<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;

enum Capability: string
{
    case AddReaction = 'add-reaction';

    case CreateInlineResponse = 'create-inline-response';

    case DeleteMessage = 'delete-message';

    case EditMessage = 'edit-message';

    case FindChannel = 'find-channel';

    case FindUser = 'find-user';

    case GetAttachment = 'get-attachment';

    case GetChannel = 'get-channel';

    case GetUser = 'get-user';

    case ListMessages = 'list-messages';

    case OpenDirectMessage = 'open-direct-message';

    case RemoveReaction = 'remove-reaction';

    case SendAttachment = 'send-attachment';

    case SendEphemeralMessage = 'send-ephemeral-message';

    case UpdateStatus = 'update-status';

    public function supportedBy(Driver $driver): bool
    {
        return match ($this) {
            self::AddReaction => $driver instanceof SupportsAddReactions,
            self::CreateInlineResponse => $driver instanceof SupportsCreateInlineResponses,
            self::DeleteMessage => $driver instanceof SupportsDeleteMessages,
            self::EditMessage => $driver instanceof SupportsEditMessages,
            self::FindChannel => $driver instanceof SupportsFindChannels,
            self::FindUser => $driver instanceof SupportsFindUsers,
            self::GetAttachment => $driver instanceof SupportsGetAttachments,
            self::GetChannel => $driver instanceof SupportsGetChannels,
            self::GetUser => $driver instanceof SupportsGetUsers,
            self::ListMessages => $driver instanceof SupportsListMessages,
            self::OpenDirectMessage => $driver instanceof SupportsOpenDirectMessages,
            self::RemoveReaction => $driver instanceof SupportsRemoveReactions,
            self::SendAttachment => $driver instanceof SupportsSendAttachments,
            self::SendEphemeralMessage => $driver instanceof SupportsSendEphemeralMessages,
            self::UpdateStatus => $driver instanceof SupportsUpdateStatuses,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::AddReaction => 'adding reactions',
            self::CreateInlineResponse => 'inline responses',
            self::DeleteMessage => 'deleting messages',
            self::EditMessage => 'editing messages',
            self::FindChannel => 'channel lookups',
            self::FindUser => 'user lookups by name',
            self::GetAttachment => 'receiving attachments',
            self::GetChannel => 'channel metadata',
            self::GetUser => 'user lookups',
            self::ListMessages => 'message history',
            self::OpenDirectMessage => 'direct messages',
            self::RemoveReaction => 'removing reactions',
            self::SendAttachment => 'sending attachments',
            self::SendEphemeralMessage => 'ephemeral messages',
            self::UpdateStatus => 'typing indicators',
        };
    }
}
