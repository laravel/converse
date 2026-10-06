<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\Tests\Fixtures\SupportAgent;

it('streams an agent turn as agent user interaction frames', function (): void {
    SupportAgent::fake(['Hello!']);

    $response = TestResponse::fromBaseResponse(
        (new SupportAgent)
            ->stream('Hi there')
            ->usingAgentUserInteractionProtocol('thread-1', 'run-1')
            ->toResponse(Request::create('/')),
    );

    $frames = streamFrames($response);

    expect($response->headers->get('Content-Type'))->toStartWith('text/event-stream')
        ->and($frames->first())->toMatchArray(['type' => 'RUN_STARTED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and($frames->last())->toMatchArray(['type' => 'RUN_FINISHED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and($frames->pluck('type'))->toContain('TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END')
        ->and($frames->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))->toBe('Hello!');
});
