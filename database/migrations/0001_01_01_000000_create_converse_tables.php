<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('converse_threads', function (Blueprint $table): void {
            $table->id();
            $table->string('bot');
            $table->string('connection');
            $table->string('external_id');
            $table->string('type')->nullable();
            $table->string('agent_conversation_id')->nullable();
            $table->timestamp('subscribed_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['bot', 'connection', 'external_id']);
        });

        Schema::create('converse_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('role');
            $table->string('status');
            $table->string('external_id')->nullable();
            $table->json('external_user')->nullable();
            $table->text('text');
            $table->string('type');
            $table->json('attachments')->nullable();
            $table->timestamp('external_sent_at', 6);
            $table->timestamp('external_edited_at', 6)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['thread_id', 'external_id']);
            $table->index(['thread_id', 'status', 'external_sent_at']);
        });

        Schema::create('converse_runs', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('thread_lock')->unique();
            $table->string('status', 20);
            $table->unsignedInteger('last_sequence')->default(0);
            $table->unsignedInteger('stream_version');
            $table->string('prompt_message_id', 64)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at');
            $table->unsignedInteger('timeout_seconds');
            $table->timestamps();

            $table->index(['thread_id', 'status']);
        });

        Schema::create('converse_run_events', function (Blueprint $table): void {
            $table->id();
            $table->string('run_id', 64);
            $table->foreign('run_id')->references('id')->on('converse_runs')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->longText('payload');
            $table->timestamp('created_at')->nullable();

            $table->unique(['run_id', 'sequence']);
        });

        Schema::create('converse_approvals', function (Blueprint $table): void {
            $table->string('token', 64)->primary();
            $table->string('bot');
            $table->string('thread');
            $table->string('user')->nullable();
            $table->longText('continuation');
            $table->boolean('awaiting_reply')->default(true);
            $table->timestamp('expires_at')->index();
            $table->timestamp('created_at')->nullable();

            $table->index(['bot', 'thread']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('converse_approvals');
        Schema::dropIfExists('converse_run_events');
        Schema::dropIfExists('converse_runs');
        Schema::dropIfExists('converse_messages');
        Schema::dropIfExists('converse_threads');
    }

    /**
     * Get the database connection name to use for the migration.
     */
    public function getConnection(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnection();
    }
};
