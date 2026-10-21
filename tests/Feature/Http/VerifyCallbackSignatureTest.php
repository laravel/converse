<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laravel\Converse\Support\CallbackSigner;

beforeEach(function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');

    Route::post('/callbacks', fn (): string => 'ok')->middleware('converse.signed');
    Route::post('/strict-callbacks', fn (): string => 'ok')->middleware('converse.signed:10');
});

function deliver(string $uri = '/callbacks', array $overrides = [], string $body = '{"type":"action"}', ?int $signedAt = null)
{
    $timestamp = (string) ($signedAt ?? time());
    $signature = new CallbackSigner()->sign($timestamp, 'nonce-1', $body);

    $headers = array_merge([
        'Converse-Timestamp' => $timestamp,
        'Converse-Nonce' => 'nonce-1',
        'Converse-Signature' => $signature,
    ], $overrides);

    $server = collect($headers)->mapWithKeys(fn (string $value, string $name): array => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value])->all();

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

it('accepts a correctly signed request', function (): void {
    deliver()->assertOk()->assertSee('ok');
});

it('rejects a request signed with another secret', function (): void {
    $forged = new CallbackSigner()->sign((string) time(), 'nonce-1', '{"type":"action"}');
    config()->set('converse.callbacks.signing_secret', 'other-secret');

    deliver(overrides: ['Converse-Signature' => $forged])->assertForbidden();
});

it('rejects a request whose body was altered after signing', function (): void {
    $signed = new CallbackSigner()->sign((string) time(), 'nonce-1', '{"type":"action"}');

    deliver(overrides: ['Converse-Signature' => $signed], body: '{"type":"tampered"}')->assertForbidden();
});

it('rejects a request without signature headers', function (): void {
    test()->call('POST', '/callbacks', [], [], [], [], '{"type":"action"}')->assertForbidden();
});

it('rejects a replayed request outside the default tolerance', function (): void {
    deliver(signedAt: time() - 301)->assertForbidden();
});

it('rejects a request timestamped in the future', function (): void {
    deliver(signedAt: time() + 301)->assertForbidden();
});

it('accepts a request inside the default tolerance', function (): void {
    deliver(signedAt: time() - 290)->assertOk();
});

it('applies the tolerance given as a middleware parameter', function (): void {
    deliver('/strict-callbacks', signedAt: time() - 30)->assertForbidden();
    deliver('/strict-callbacks', signedAt: time() - 5)->assertOk();
});

it('rejects a timestamp that is not a number', function (): void {
    deliver(overrides: ['Converse-Timestamp' => 'yesterday'])->assertForbidden();
});
