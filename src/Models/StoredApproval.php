<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Exceptions\ShouldNotHappenException;

/**
 * @property string $token
 * @property string $bot
 * @property string $thread
 * @property string|null $user
 * @property string $continuation
 * @property bool $awaiting_reply
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 */
class StoredApproval extends Model
{
    use MassPrunable;

    public const null UPDATED_AT = null;

    protected $table = 'converse_approvals';

    protected $primaryKey = 'token';

    protected $keyType = 'string';

    public $incrementing = false;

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
            'awaiting_reply' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function toContinuation(): ApprovalContinuation
    {
        $continuation = Crypt::decrypt($this->continuation);

        if (! $continuation instanceof ApprovalContinuation) {
            throw new ShouldNotHappenException("Approval [{$this->token}] holds no continuation.");
        }

        return $continuation;
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', Date::now());
    }
}
