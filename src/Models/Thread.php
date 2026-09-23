<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Attachment;
use Laravel\Converse\Attachments\StagingDirectory;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Thread as ConverseThread;

/**
 * @property int $id
 * @property string $bot
 * @property string $connection
 * @property string $external_id
 * @property ThreadType $type
 * @property string|null $agent_conversation_id
 * @property CarbonImmutable|null $subscribed_at
 * @property array<string, mixed>|null $meta
 */
class Thread extends Model
{
    use Prunable;

    protected $table = 'converse_threads';

    /** @var array<int, string> */
    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnectionName();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ThreadType::class,
            'meta' => 'array',
            'subscribed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ConverseManager::messageModel(), 'thread_id');
    }

    /**
     * @return HasMany<Run, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(ConverseManager::runModel(), 'thread_id');
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Date::now()->subDays(max(1, (int) config('converse.storage.retention')));

        return static::query()
            ->whereNull('subscribed_at')
            ->where('created_at', '<=', $cutoff)
            ->whereDoesntHave('messages', fn (Builder $query): Builder => $query->where('created_at', '>', $cutoff))
            ->whereDoesntHave('runs', fn (Builder $query): Builder => $query->where('created_at', '>', $cutoff));
    }

    protected function pruning(): void
    {
        rescue(fn (): bool => Storage::disk(Attachment::defaultDisk())
            ->deleteDirectory(StagingDirectory::forThread($this->toOriginal())));
    }

    public function toOriginal(): ConverseThread
    {
        return ConverseThread::fromExternalId((string) $this->getAttribute('connection'), $this->external_id, directMessage: $this->isDirectMessage(), bot: $this->bot ?: null);
    }

    public function isDirectMessage(): bool
    {
        return $this->type === ThreadType::DirectMessage;
    }
}
