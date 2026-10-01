<?php

use Illuminate\Support\Facades\Route;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Facades\Converse;

Route::get('/', function () {
    return response()->json([
        'package' => 'laravel/converse',
        'bots' => array_keys(Converse::bots()),
        'connections' => Converse::bot('knowledge')->getConnections(),
        'agent_attached' => Converse::bot('knowledge') instanceof AgentBot,
        'webhook' => url('/converse/{bot}/{connection}'),
        'outbound' => [
            url('/demo/{connection}/channel/{channel}'),
            url('/demo/{connection}/thread/{channel}/{thread}'),
            url('/demo/{connection}/dm/{recipient}'),
        ],
    ]);
});

Route::get('/demo/{connection}/channel/{channel}', function (string $connection, string $channel) {
    $sent = Converse::bot('knowledge')->thread($connection, $channel)->send('The nightly deploy finished.');

    return response()->json($sent);
});

Route::get('/demo/{connection}/thread/{channel}/{thread}', function (string $connection, string $channel, string $thread) {
    $sent = Converse::bot('knowledge')->thread($connection, $channel, $thread)->send('Replying in an existing thread.');

    return response()->json($sent);
});

Route::get('/demo/{connection}/dm/{recipient}', function (string $connection, string $recipient) {
    $sent = Converse::bot('knowledge')->directMessage($connection, $recipient)->send('A private note, with no inbound event.');

    return response()->json($sent);
});
