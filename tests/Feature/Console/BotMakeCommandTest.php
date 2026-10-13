<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laravel\Converse\Tests\Fixtures\UsesOwnApplicationSkeleton;

pest()->use(UsesOwnApplicationSkeleton::class);

beforeAll(fn () => static::copyApplicationSkeleton());

afterAll(fn () => static::removeApplicationSkeleton());

afterEach(function (): void {
    File::deleteDirectory(app_path('Bots'));
    File::deleteDirectory(app_path('Ai'));
});

it('generates a bot handler class', function (): void {
    $this->artisan('make:bot', ['name' => 'SupportBot'])->assertSuccessful();

    expect(File::get(app_path('Bots/SupportBot.php')))
        ->toContain('namespace App\Bots;')
        ->toContain('class SupportBot implements HandlesMentions')
        ->toContain('public function handleMention(Message $message): void')
        ->toContain('$message->user()->name()');
});

it('generates an agent that remembers its conversations', function (): void {
    $this->artisan('make:bot', ['name' => 'SupportAgent', '--agent' => true])->assertSuccessful();

    expect(File::exists(app_path('Bots/SupportAgent.php')))->toBeFalse()
        ->and(File::get(app_path('Ai/Agents/SupportAgent.php')))
        ->toContain('namespace App\Ai\Agents;')
        ->toContain('class SupportAgent implements Agent, Conversational, HasTools')
        ->toContain('use Promptable, RemembersConversations;')
        ->toContain('public function instructions(): Stringable|string')
        ->toContain('public function tools(): iterable');
});
