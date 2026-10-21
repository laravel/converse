<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\Support\CallbackSigner;

beforeEach(function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');

    Route::post('/callbacks', fn (): string => 'ok')->middleware('converse.signed');
    Route::post('/strict-callbacks', fn (): string => 'ok')->middleware('converse.signed:10');
});

function deliverSignedCallback(string $uri = '/callbacks', array $overrides = [], string $body = '{"type":"action"}', ?int $signedAt = null, ?string $nonce = null)
{
    $timestamp = (string) ($signedAt ?? time());
    $nonce ??= Str::random(32);
    $signature = new CallbackSigner()->sign($timestamp, $nonce, $body);

    $headers = array_merge([
        'Converse-Timestamp' => $timestamp,
        'Converse-Nonce' => $nonce,
        'Converse-Signature' => $signature,
    ], $overrides);

    $server = collect($headers)->mapWithKeys(fn (string $value, string $name): array => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value])->all();

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

it('accepts a correctly signed request', function (): void {
    deliverSignedCallback()->assertOk()->assertSee('ok');
});

it('rejects a request signed with another secret', function (): void {
    $forged = new CallbackSigner()->sign((string) time(), 'nonce-1', '{"type":"action"}');
    config()->set('converse.callbacks.signing_secret', 'other-secret');

    deliverSignedCallback(overrides: ['Converse-Signature' => $forged])->assertForbidden();
});

it('rejects a request whose body was altered after signing', function (): void {
    $signed = new CallbackSigner()->sign((string) time(), 'nonce-1', '{"type":"action"}');

    deliverSignedCallback(overrides: ['Converse-Signature' => $signed], body: '{"type":"tampered"}')->assertForbidden();
});

it('rejects a request without signature headers', function (): void {
    test()->call('POST', '/callbacks', [], [], [], [], '{"type":"action"}')->assertForbidden();
});

it('rejects a replayed request outside the default tolerance', function (): void {
    deliverSignedCallback(signedAt: time() - 301)->assertForbidden();
});

it('rejects a request timestamped in the future', function (): void {
    deliverSignedCallback(signedAt: time() + 301)->assertForbidden();
});

it('accepts a request inside the default tolerance', function (): void {
    deliverSignedCallback(signedAt: time() - 290)->assertOk();
});

it('applies the tolerance given as a middleware parameter', function (): void {
    deliverSignedCallback('/strict-callbacks', signedAt: time() - 30)->assertForbidden();
    deliverSignedCallback('/strict-callbacks', signedAt: time() - 5)->assertOk();
});

it('rejects a timestamp that is not a number', function (): void {
    deliverSignedCallback(overrides: ['Converse-Timestamp' => 'yesterday'])->assertForbidden();
});

it('rejects a request that repeats a nonce already accepted', function (): void {
    deliverSignedCallback(nonce: 'nonce-1')->assertOk();
    deliverSignedCallback(nonce: 'nonce-1')->assertForbidden();
});

it('does not remember the nonce of a request that failed verification', function (): void {
    deliverSignedCallback(overrides: ['Converse-Signature' => 'v1=invalid'], nonce: 'nonce-1')->assertForbidden();
    deliverSignedCallback(nonce: 'nonce-1')->assertOk();
});

it('refuses to sign or verify without a secret', function (): void {
    config()->set('converse.callbacks.signing_secret', '');

    new CallbackSigner()->sign((string) time(), 'nonce-1', '{}');
})->throws(InvalidActionCallbackException::class, 'converse.callbacks.signing_secret');
