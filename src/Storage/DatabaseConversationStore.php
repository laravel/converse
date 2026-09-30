<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Storage\Concerns\StoresApprovals;
use Laravel\Converse\Storage\Concerns\StoresThreadState;
use Laravel\Converse\Storage\Concerns\StoresTranscript;
use Laravel\Converse\Thread;

class DatabaseConversationStore implements ConversationStore
{
    use StoresApprovals;
    use StoresThreadState;
    use StoresTranscript;

    public function __construct(
        protected ThreadCoordinator $coordinator,
    ) {}

    /**
     * @return ($create is true ? ThreadModel : ThreadModel|null)
     */
    protected function threadRow(Thread $thread, bool $create = false, ?bool $directMessage = null): ?ThreadModel
    {
        $attributes = $this->threadAttributes($thread);

        $query = ConverseManager::threadModel()::query();

        $directMessage ??= $thread->isDirectMessage() ? true : null;

        $type = $directMessage === null ? null : ThreadType::fromDirectMessage($directMessage);

        $threadRow = $create
            ? $query->firstOrCreate($attributes, ['type' => $type ?? ThreadType::Channel])
            : $query->where($attributes)->first();

        if ($threadRow !== null && $type instanceof ThreadType && $threadRow->type !== $type) {
            $threadRow->forceFill(['type' => $type])->save();
        }

        return $threadRow;
    }

    /**
     * @return array<string, mixed>
     */
    protected function threadAttributes(Thread $thread): array
    {
        return [
            'bot' => $thread->bot() ?? '',
            'connection' => $thread->connection(),
            'external_id' => $thread->externalId(),
        ];
    }

    /**
     * @return Collection<int, ThreadModel>
     */
    protected function threadRows(Thread $thread): Collection
    {
        return ConverseManager::threadModel()::query()
            ->where('bot', $thread->bot() ?? '')
            ->where('connection', $thread->connection())
            ->when(
                $thread->id() !== null,
                fn (Builder $query): Builder => $query->where('external_id', $thread->externalId()),
                fn (Builder $query): Builder => $query->where(fn (Builder $nested): Builder => $nested
                    ->where('external_id', $thread->forChannel()->externalId())
                    ->orWhereRaw(
                        "external_id like ? escape '!'",
                        [str_replace(['%', '_'], ['!%', '!_'], $thread->externalIdPrefix()).'%'],
                    )),
            )
            ->get()
            ->keyBy(fn (ThreadModel $threadRow): int => (int) $threadRow->getKey());
    }
}
