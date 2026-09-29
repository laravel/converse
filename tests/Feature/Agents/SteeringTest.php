<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\SteerAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];
    SteerAgent::$prompts = [];
    SteerAgent::$midStream = null;
    $this->converse = Converse::fake();
});

it('steers an in-flight run when a queued message arrives', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', SteerAgent::class)->connection('telegram');

    SteerAgent::$midStream = function () use ($thread): void {
        Converse::incoming('support', new Message(
            $thread,
            'actually, cancel that',
            new User('U1'),
            new DateTimeImmutable,
            isDirectMessage: true,
            id: 'M2',
        ));

        usleep(1_050_000);
    };

    Converse::incoming('support', new Message(
        $thread,
        'delete the deployment',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
        id: 'M1',
    ));

    expect(SteerAgent::$prompts)->toHaveCount(2)
        ->and(SteerAgent::$prompts[0])->toContain('delete the deployment')
        ->and(SteerAgent::$prompts[0])->not->toContain('actually, cancel that')
        ->and(SteerAgent::$prompts[1])->toMatch("/<content>\ndelete the deployment\n<\/content>.*<content>\nactually, cancel that\n<\/content>/s");

    $this->converse->assertSent('Part done');

    expect($this->converse->sent())->toHaveCount(1)
        ->and(MessageModel::query()->where('role', 'user')->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('ignores a duplicate delivery of the message a run is answering', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', SteerAgent::class)->connection('telegram');

    SteerAgent::$midStream = function () use ($thread): void {
        Converse::incoming('support', new Message(
            $thread,
            'deploy it',
            new User('U1'),
            new DateTimeImmutable,
            isDirectMessage: true,
            id: 'M1',
        ));
    };

    Converse::incoming('support', new Message(
        $thread,
        'deploy it',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
        id: 'M1',
    ));

    expect(SteerAgent::$prompts)->toHaveCount(1)
        ->and(SteerAgent::$prompts[0])->toContain("<content>\ndeploy it\n</content>")
        ->and($this->converse->sent())->toHaveCount(1)
        ->and(MessageModel::query()->where('role', 'user')->count())->toBe(1);
});

it('keeps the agent conversation when a steer lands after the run', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');
    $arrived = false;

    Converse::agent('support', function () use ($thread, &$arrived): MemoryAgent {
        if (! $arrived) {
            $arrived = true;

            Converse::incoming('support', new Message(
                $thread,
                'and hurry',
                new User('U1'),
                new DateTimeImmutable,
                isDirectMessage: true,
                id: 'M2',
            ));
        }

        return new MemoryAgent;
    })->connection('telegram');

    Converse::incoming('support', new Message(
        $thread,
        'ship it',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
        id: 'M1',
    ));

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBe(['conversation-one'])
        ->and(end(MemoryAgent::$prompts))->toMatch("/<content>\nship it\n<\/content>.*<content>\nand hurry\n<\/content>/s")
        ->and($this->converse->sent())->toHaveCount(1);
});

it('answers a burst of rapid messages once', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');
    $next = 2;

    Converse::agent('support', function () use ($thread, &$next): SteerAgent {
        if ($next <= 8) {
            Converse::incoming('support', new Message(
                $thread,
                (string) $next,
                new User('U1'),
                new DateTimeImmutable,
                isDirectMessage: true,
                id: 'M'.$next++,
            ));
        }

        return new SteerAgent;
    })->connection('telegram');

    Converse::incoming('support', new Message($thread, '1', new User('U1'), new DateTimeImmutable, isDirectMessage: true, id: 'M1'));

    $this->converse->assertSent('Part done');

    expect($this->converse->sent())->toHaveCount(1)
        ->and(SteerAgent::$prompts)->toHaveCount(8)
        ->and(end(SteerAgent::$prompts))->toMatch('/'.implode('.*', array_map(fn (int $number): string => "<content>\n{$number}\n<\/content>", range(1, 8))).'/s')
        ->and(MessageModel::query()->where('role', 'user')->where('status', MessageStatus::Completed)->count())->toBe(8)
        ->and(MessageModel::query()->where('role', 'user')->where('status', MessageStatus::Pending)->count())->toBe(0);
});
