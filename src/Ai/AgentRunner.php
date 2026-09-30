<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Files\File;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Ai\Concerns\HandlesApprovals;
use Laravel\Converse\Ai\Concerns\ResolvesAgents;
use Laravel\Converse\Ai\Concerns\TracksDelivery;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\SteeredException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;
use Throwable;

class AgentRunner
{
    use HandlesApprovals;
    use ResolvesAgents;
    use TracksDelivery;

    public const string SILENT = '<converse:nothing-to-report/>';

    public const string REJECTED = 'That tool request was rejected, so it was not run.';

    protected const float TYPING_INTERVAL = 4.0;

    protected const float STEER_INTERVAL = 1.0;

    public function __construct(
        protected Container $container,
        protected ThreadCoordinator $coordinator,
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(AgentBot $bot, Message $message, Thread $thread): void
    {
        $messages = $message->batch();

        if (($delivery = $this->delivery($thread, $messages)) !== null) {
            $thread->send(Markdown::make($delivery));
            $this->conversations->forgetMeta($thread, 'agent_delivery');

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
            interrupted: fn (): bool => $this->coordinator->isSteered($thread),
            onCompleted: $this->rememberDelivery($thread, $messages),
            scheduled: $message->isScheduled(),
        );
    }

    public function handleAction(AgentBot $bot, Action $action, Thread $thread): void
    {
        $message = Message::make(
            $action->thread(),
            '',
            $action->user(),
            new DateTimeImmutable,
        )->withDirectMessage($action->isDirectMessage())
            ->withId($action->messageId())
            ->withEventId($action->eventId());

        $this->turn(
            $bot,
            $message,
            $thread,
            $action->toContext(),
            collect(),
            interrupted: fn (): bool => false,
            onCompleted: $this->rememberConversation($thread),
        );
    }

    protected function decide(AgentBot $bot, Thread $thread, User $user, string $token, bool $approved): void
    {
        $continuation = $this->conversations->consumeApproval($thread, $token, $user->id());

        if (! $continuation instanceof ApprovalContinuation) {
            $thread->sendEphemeral('This approval request is invalid or has expired.');

            return;
        }

        $message = $continuation->message();
        $agent = $this->agentFor($bot, $message, $thread);

        if (! $this->remembersConversations($agent)) {
            $thread->sendEphemeral('This agent cannot resume approval requests.');

            return;
        }

        $decisions = $continuation->approval()->decisions($approved);

        $agent->continue($continuation->conversationId(), as: $continuation->participant());

        $delivered = false;
        $remember = $this->rememberConversation($thread, $delivered);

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
            $this->conversations->putApproval($thread, $token, $continuation, $this->approvalSeconds());

            throw $throwable;
        }

        $thread->resolveApproval($continuation->approval(), $continuation->card(), $decisions);

        if (! $delivered && ! $approved) {
            $this->acknowledgeRejection($thread, $completed);
        }

        $this->requestApproval($bot, $message, $thread, $completed);
    }

    /**
     * @param  Collection<int, File>  $attachments
     * @param  Closure(): bool  $interrupted
     * @param  Closure(StreamedAgentResponse, string): void  $onCompleted
     */
    protected function turn(AgentBot $bot, Message $message, Thread $thread, string $prompt, Collection $attachments, Closure $interrupted, Closure $onCompleted, bool $scheduled = false): void
    {
        $completed = $this->whileTyping($thread, function () use ($bot, $message, $thread, $prompt, $attachments, $interrupted, $onCompleted, $scheduled): ?StreamedAgentResponse {
            $agent = $this->agentFor($bot, $message, $thread);

            $this->resume($agent, $thread);

            return $this->run($agent, $prompt, $attachments, $thread, $interrupted, $onCompleted, $scheduled);
        });

        $this->requestApproval($bot, $message, $thread, $completed);
    }

    protected function resume(Agent $agent, Thread $thread): void
    {
        if (! $this->remembersConversations($agent)) {
            return;
        }

        $conversationId = $this->conversations->agentConversation($thread);

        if ($conversationId === null) {
            $agent->forParticipant(new AgentParticipant(random_int(1, PHP_INT_MAX)));
        } else {
            $agent->continue($conversationId);
        }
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

                $thread->updateStatus("Running {$event->toolCall->name}...");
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
        $thread->updateStatus();

        try {
            return $callback();
        } finally {
            $thread->clearStatus();
        }
    }

    protected function withoutSilence(string $text): string
    {
        return trim($text) === static::SILENT ? '' : $text;
    }
}
