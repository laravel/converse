<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Files\File;
use Laravel\Ai\Middleware\RememberConversation;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Storage\StoredMessage;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ApprovalStore;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\SteeredException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;
use Throwable;

class AgentRunner
{
    public const string APPROVE_ACTION = Approval::APPROVE_ACTION;

    public const string REJECT_ACTION = Approval::REJECT_ACTION;

    public const string SILENT = '<converse:nothing-to-report/>';

    public const string REJECTED = 'That tool request was rejected, so it was not run.';

    protected const float TYPING_INTERVAL = 4.0;

    protected const float STEER_INTERVAL = 1.0;

    public function __construct(
        protected Container $container,
        protected ThreadCoordinator $coordinator,
        protected ConversationStore $conversations,
        protected ThreadContext $context,
        protected ApprovalStore $approvals,
    ) {}

    public function handle(Bot $bot, Message $message, Thread $thread): void
    {
        $messages = $message->batch();

        if (($delivery = $this->delivery($bot->name(), $message->thread(), $messages)) !== null) {
            $thread->send(Markdown::make($delivery));
            $this->conversations->forgetMeta($message->thread(), 'agent_delivery', $bot->name());

            return;
        }

        $prompt = $messages->implode(fn (Message $turn): string => $turn->toContext(), "\n\n");

        if ($message->isScheduled()) {
            $prompt .= "\n\n".$this->scheduledInstruction();
        }

        $this->turn(
            $bot,
            $message,
            $thread,
            $prompt,
            AgentAttachments::for($messages),
            interrupted: fn (): bool => $this->coordinator->steered($bot->name(), $message->thread()),
            onCompleted: $this->rememberDelivery($bot->name(), $message->thread(), $messages),
            scheduled: $message->isScheduled(),
        );
    }

    public function handleAction(Bot $bot, Action $action, Thread $thread): void
    {
        $message = new Message(
            $action->thread(),
            '',
            $action->user(),
            new DateTimeImmutable,
            isDirectMessage: $action->isDirectMessage(),
            id: $action->messageId(),
            eventId: $action->eventId(),
        );

        $this->turn(
            $bot,
            $message,
            $thread,
            $action->toContext(),
            collect(),
            interrupted: fn (): bool => false,
            onCompleted: $this->rememberConversation($bot->name(), $action->thread()),
        );
    }

    public function handleApproval(Bot $bot, Action $action, Thread $thread): void
    {
        $this->decide($bot, $thread, $action->user(), (string) $action->value(), $action->actionId() === static::APPROVE_ACTION);
    }

    public function handleApprovalReply(Bot $bot, Message $message, Thread $thread): bool
    {
        $approved = Approval::decisionFromReply($message->text());

        if ($approved === null || $message->isScheduled()) {
            return false;
        }

        $token = $this->approvals->pendingFor($bot->name(), $thread);

        if ($token === null) {
            return false;
        }

        $this->decide($bot, $thread, $message->user(), $token, $approved);

        return true;
    }

    public function handlesApproval(Action $action): bool
    {
        return in_array($action->actionId(), [static::APPROVE_ACTION, static::REJECT_ACTION], true);
    }

    protected function decide(Bot $bot, Thread $thread, User $user, string $token, bool $approved): void
    {
        $continuation = $this->approvals->consume($token, $bot->name(), $thread, $user->id());

        if (! $continuation instanceof ApprovalContinuation) {
            $thread->sendEphemeral('This approval request is invalid or has expired.');

            return;
        }

        $message = $continuation->message();
        $agent = $this->agentFor($bot, $message, $thread);

        if (! static::remembersConversations($agent)) {
            $thread->sendEphemeral('This agent cannot resume approval requests.');

            return;
        }

        $decisions = $continuation->approvalIds()
            ->mapWithKeys(fn (string $id): array => [$id => $approved])
            ->all();

        $agent->continue($continuation->conversationId(), as: $continuation->participant());

        $delivered = false;
        $remember = $this->rememberConversation($bot->name(), $thread, $delivered);

        try {
            $completed = $this->whileTyping($thread, fn (): ?StreamedAgentResponse => $this->run(
                $agent,
                Decisions::from($decisions),
                collect(),
                $thread,
                interrupted: fn (): bool => false,
                onCompleted: $remember,
                scheduled: $message->isScheduled(),
            ));
        } catch (Throwable $throwable) {
            $this->approvals->put($token, $continuation, $this->approvalSeconds());

            throw $throwable;
        }

        $thread->resolveApproval($continuation->card(), $decisions);

        if (! $delivered && ! $approved) {
            $this->acknowledgeRejection($thread, $completed);
        }

        $this->requestApproval($bot, $message, $thread, $completed);
    }

    /**
     * @phpstan-assert-if-true RemembersConversations $agent
     */
    public static function remembersConversations(Agent $agent): bool
    {
        return RememberConversation::appliesTo($agent);
    }

    public static function newestStoredMessage(AiConversationStore $store, string $conversationId): ?StoredMessage
    {
        if (! $store instanceof PaginatesConversations) {
            return null;
        }

        return collect($store->paginateConversationMessages($conversationId, 1)->items())->first();
    }

    /**
     * @param  Collection<int, File>  $attachments
     * @param  Closure(): bool  $interrupted
     * @param  Closure(StreamedAgentResponse, string): void  $onCompleted
     */
    protected function turn(Bot $bot, Message $message, Thread $thread, string $prompt, Collection $attachments, Closure $interrupted, Closure $onCompleted, bool $scheduled = false): void
    {
        $completed = $this->whileTyping($thread, function () use ($bot, $message, $thread, $prompt, $attachments, $interrupted, $onCompleted, $scheduled): ?StreamedAgentResponse {
            $agent = $this->agentFor($bot, $message, $thread);

            $this->resume($agent, $bot->name(), $message->thread());

            return $this->run($agent, $prompt, $attachments, $thread, $interrupted, $onCompleted, $scheduled);
        });

        $this->requestApproval($bot, $message, $thread, $completed);
    }

    protected function resume(Agent $agent, string $bot, Thread $thread): void
    {
        if (! static::remembersConversations($agent)) {
            return;
        }

        $conversationId = $this->conversations->agentConversation($bot, $thread);

        if ($conversationId === null) {
            $agent->forParticipant(new AgentParticipant(random_int(1, PHP_INT_MAX)));
        } else {
            $agent->continue($conversationId);
        }
    }

    protected function agentFor(Bot $bot, Message $message, Thread $thread): Agent
    {
        $agent = $this->context->for($thread, fn (): Agent => $bot->resolveAgent(['message' => $message, 'thread' => $thread]));

        return $this->withConverseTools($agent, $bot);
    }

    /**
     * @param  iterable<int, mixed>  $stream
     * @param  Closure(): bool  $interrupted
     */
    protected function consume(iterable $stream, Thread $thread, Closure $interrupted): string
    {
        $adapter = new StreamAdapter;
        $text = '';
        $checkedAt = microtime(true);
        $typedAt = null;

        foreach ($stream as $event) {
            if ($event instanceof ToolCall && ($typedAt === null || microtime(true) - $typedAt >= static::TYPING_INTERVAL)) {
                $typedAt = microtime(true);

                $thread->typing("Running {$event->toolCall->name}...");
            }

            $text .= $adapter->text($event);

            if (microtime(true) - $checkedAt >= static::STEER_INTERVAL) {
                $checkedAt = microtime(true);

                if ($interrupted()) {
                    throw new SteeredException;
                }
            }
        }

        return $text;
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    protected function delivery(string $bot, Thread $thread, Collection $messages): ?string
    {
        $delivery = data_get($this->conversations->meta($thread, $bot), 'agent_delivery');

        if (! is_array($delivery)
            || ! is_array($delivery['messages'] ?? null)
            || ! is_string($delivery['text'] ?? null)
            || $delivery['messages'] !== $this->messageKeys($messages)) {
            return null;
        }

        return $delivery['text'];
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return array<int, string>
     */
    protected function messageKeys(Collection $messages): array
    {
        return $messages
            ->map(fn (Message $message): string => $message->id() ?? "storage:{$message->storageId()}")
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return Closure(StreamedAgentResponse, string): void
     */
    protected function rememberConversation(string $bot, Thread $thread, ?bool &$delivered = null): Closure
    {
        return function (StreamedAgentResponse $response, string $text) use ($bot, $thread, &$delivered): void {
            $delivered = trim($text) !== '';

            if ($response->conversationId !== null) {
                $this->conversations->putAgentConversation($bot, $thread, $response->conversationId);
            }
        };
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return Closure(StreamedAgentResponse, string): void
     */
    protected function rememberDelivery(string $bot, Thread $thread, Collection $messages): Closure
    {
        $remember = $this->rememberConversation($bot, $thread);

        return function (StreamedAgentResponse $response, string $text) use ($remember, $bot, $thread, $messages): void {
            $remember($response, $text);

            if (trim($text) !== '') {
                $this->conversations->putMeta($thread, 'agent_delivery', [
                    'messages' => $this->messageKeys($messages),
                    'text' => $text,
                ], $bot);
            }
        };
    }

    protected function acknowledgeRejection(Thread $thread, ?StreamedAgentResponse $completed): void
    {
        if ($completed instanceof StreamedAgentResponse && $completed->pendingApprovals->isNotEmpty()) {
            return;
        }

        $thread->send(static::REJECTED);
    }

    protected function requestApproval(Bot $bot, Message $message, Thread $thread, ?StreamedAgentResponse $response): void
    {
        if (! $response instanceof StreamedAgentResponse || $response->pendingApprovals->isEmpty()) {
            return;
        }

        if ($response->conversationId === null) {
            $thread->send('Tool approval requires durable Laravel AI memory.');

            return;
        }

        $token = Str::random(40);

        $card = $thread->requestApproval(new Approval(
            $token,
            $response->pendingApprovals->map(fn (PendingApproval $approval): ApprovalTool => new ApprovalTool(
                $approval->id,
                $approval->tool,
                $approval->arguments,
                $approval->reason,
            )),
        ));

        $this->approvals->put($token, new ApprovalContinuation(
            $bot->name(),
            $message->thread()->encode(),
            $message->isScheduled() ? null : $message->user()->id(),
            $message,
            $response->conversationId,
            $response->pendingApprovals->pluck('id')->values(),
            $card,
            $response->conversationUser instanceof AgentParticipant ? $response->conversationUser : null,
        ), $this->approvalSeconds());
    }

    protected function approvalSeconds(): int
    {
        return (int) config('converse.processing.approval_ttl');
    }

    /**
     * @param  Collection<int, File>  $attachments
     * @param  Closure(): bool  $interrupted
     * @param  Closure(StreamedAgentResponse, string): void  $onCompleted
     */
    protected function run(Agent $agent, mixed $prompt, Collection $attachments, Thread $thread, Closure $interrupted, Closure $onCompleted, bool $scheduled = false): ?StreamedAgentResponse
    {
        return $this->context->for($thread, function () use ($agent, $prompt, $attachments, $thread, $interrupted, $onCompleted, $scheduled): ?StreamedAgentResponse {
            $completed = null;

            $text = $this->consume(
                $agent->stream($prompt, $attachments->all())->then(
                    function (StreamedAgentResponse $response) use (&$completed): void {
                        $completed = $response;
                    },
                ),
                $thread,
                $interrupted,
            );

            if ($scheduled) {
                $text = $this->withoutSilence($text);
            }

            if ($interrupted()) {
                if ($completed instanceof StreamedAgentResponse) {
                    $onCompleted($completed, '');
                }

                throw new SteeredException;
            }

            if ($completed instanceof StreamedAgentResponse) {
                $onCompleted($completed, $text);
            }

            if (trim($text) !== '') {
                $thread->send(Markdown::make($text));
            }

            return $completed;
        });
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function whileTyping(Thread $thread, Closure $callback): mixed
    {
        $thread->typing();

        try {
            return $callback();
        } finally {
            $thread->stopTyping();
        }
    }

    protected function scheduledInstruction(): string
    {
        return implode("\n", [
            '<scheduled_turn>',
            'A schedule started this turn, so nobody is waiting on an answer.',
            'When the prompt makes delivery conditional and there is nothing to report, reply with exactly '.static::SILENT.' and nothing else. That reply is never delivered.',
            '</scheduled_turn>',
        ]);
    }

    protected function withoutSilence(string $text): string
    {
        return trim($text) === static::SILENT ? '' : $text;
    }

    protected function withConverseTools(Agent $agent, Bot $bot): Agent
    {
        if (! method_exists($agent, 'withTools')) {
            return $agent;
        }

        $name = $bot->name();

        $agent->withTools(static function (array $declared) use ($name): array {
            $names = array_map(
                ToolNameResolver::resolve(...),
                array_filter($declared, static fn (object $tool): bool => $tool instanceof Tool),
            );

            $toolset = Container::getInstance()->make(BotRegistrar::class)->registered($name)->toolset();

            return [
                ...$declared,
                ...$toolset->reject(static fn (Tool $tool): bool => in_array(ToolNameResolver::resolve($tool), $names, true)),
            ];
        });

        return $agent;
    }
}
