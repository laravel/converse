<?php

declare(strict_types=1);

namespace Laravel\Converse\Events\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Laravel\Converse\Thread;

trait InteractsWithWebTurn
{
    public function thread(): Thread
    {
        return $this->thread;
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function owner(): ?Model
    {
        $owner = $this->thread->channel()->id();
        $type = Str::before($owner, ':');
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! str_contains($owner, ':') || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return $class::query()->find(Str::after($owner, ':'));
    }
}
