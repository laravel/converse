<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Drivers\Teams\TeamsDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

function teamsSigningKey(): array
{
    static $key = null;

    if ($key === null) {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'converse'], $private), null, $private, 1);
        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($private, $privatePem);

        $key = [
            'private' => $privatePem,
            'x5c' => preg_replace('/-----[^-]+-----|\s/', '', $pem),
        ];
    }

    return $key;
}

function teamsToken(array $claims = [], array $headers = [], ?string $privateKey = null): string
{
    $encode = fn (array $value): string => rtrim(strtr(base64_encode((string) json_encode($value)), '+/', '-_'), '=');
    $now = time();

    $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'key-1', ...$headers]).'.'.$encode([
        'iss' => 'https://api.botframework.com',
        'aud' => 'app-id',
        'nbf' => $now - 10,
        'exp' => $now + 3600,
        'serviceUrl' => 'https://smba.trafficmanager.net/amer/',
        ...$claims,
    ]);

    openssl_sign($unsigned, $signature, $privateKey ?? teamsSigningKey()['private'], OPENSSL_ALGO_SHA256);

    return $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

function teamsRequest(string $token, array $payload = []): Request
{
    return Request::create('/converse/demo/teams', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], (string) json_encode($payload === [] ? payload('teams/personal_message') : $payload));
}

beforeEach(function (): void {
    config()->set('converse.connections.teams.client_id', 'app-id');
    config()->set('converse.connections.teams.tenant_id', 'tenant-1');

    $this->keys = [['kid' => 'key-1', 'x5c' => [teamsSigningKey()['x5c']], 'endorsements' => ['msteams']]];

    Http::fake([
        'login.botframework.com/v1/.well-known/keys' => fn (): PromiseInterface => Http::response(['keys' => $this->keys]),
        'login.botframework.com/*' => Http::response(['jwks_uri' => 'https://login.botframework.com/v1/.well-known/keys']),
    ]);

    $this->driver = Converse::connection('teams');
});

it('accepts a token signed by the Bot Framework for this bot', function (): void {
    expect($this->driver->verify(teamsRequest(teamsToken())))->toBeTrue();
});

it('accepts the lowercase serviceurl claim Teams sends', function (): void {
    $token = teamsToken(['serviceUrl' => null, 'serviceurl' => 'https://smba.trafficmanager.net/amer/']);

    expect($this->driver->verify(teamsRequest($token)))->toBeTrue();
});

it('caches the Bot Framework signing keys', function (): void {
    $this->driver->verify(teamsRequest(teamsToken()));
    $this->driver->verify(teamsRequest(teamsToken()));

    Http::assertSentCount(2);
});

it('refetches the signing keys once when Microsoft rotates to a new key', function (): void {
    $this->driver->verify(teamsRequest(teamsToken()));

    $this->keys = [['kid' => 'key-2', 'x5c' => [teamsSigningKey()['x5c']], 'endorsements' => ['msteams']]];

    expect($this->driver->verify(teamsRequest(teamsToken(headers: ['kid' => 'key-2']))))->toBeTrue()
        ->and($this->driver->verify(teamsRequest(teamsToken(headers: ['kid' => 'unknown']))))->toBeFalse();

    Http::assertSentCount(4);
});

it('rejects tokens with the wrong issuer, audience, expiry, or service url', function (array $claims): void {
    expect($this->driver->verify(teamsRequest(teamsToken($claims))))->toBeFalse();
})->with([
    'issuer' => [['iss' => 'https://example.com']],
    'audience' => [['aud' => 'another-app']],
    'expired' => [['exp' => time() - 600]],
    'not yet valid' => [['nbf' => time() + 600]],
    'service url' => [['serviceUrl' => 'https://evil.example.com/']],
]);

it('rejects tokens signed by an unknown key', function (): void {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $other);

    expect($this->driver->verify(teamsRequest(teamsToken(privateKey: $other))))->toBeFalse()
        ->and($this->driver->verify(teamsRequest(teamsToken(headers: ['kid' => 'missing']))))->toBeFalse();
});

it('rejects tokens that are not RS256 or not a JWT', function (): void {
    expect($this->driver->verify(teamsRequest(teamsToken(headers: ['alg' => 'none']))))->toBeFalse()
        ->and($this->driver->verify(teamsRequest('not-a-token')))->toBeFalse()
        ->and($this->driver->verify(teamsRequest('a.b.c')))->toBeFalse()
        ->and($this->driver->verify(Request::create('/converse/demo/teams', 'POST')))->toBeFalse();
});

it('rejects keys that are not endorsed for the activity channel', function (): void {
    $this->keys = [['kid' => 'key-1', 'x5c' => [teamsSigningKey()['x5c']], 'endorsements' => ['webchat']]];

    expect($this->driver->verify(teamsRequest(teamsToken())))->toBeFalse();
});

it('rejects keys without endorsements', function (): void {
    $this->keys = [['kid' => 'key-1', 'x5c' => [teamsSigningKey()['x5c']]]];

    expect($this->driver->verify(teamsRequest(teamsToken())))->toBeFalse();
});

it('rejects activities from channels other than Teams', function (): void {
    $this->keys = [['kid' => 'key-1', 'x5c' => [teamsSigningKey()['x5c']], 'endorsements' => ['msteams', 'webchat', 'directline']]];

    $payload = payload('teams/personal_message');
    $payload['channelId'] = 'webchat';

    expect($this->driver->verify(teamsRequest(teamsToken(), $payload)))->toBeFalse();
});

it('rejects activities without a string channel id', function (mixed $channel): void {
    $payload = payload('teams/personal_message');

    if ($channel === null) {
        unset($payload['channelId']);
    } else {
        $payload['channelId'] = $channel;
    }

    expect($this->driver->verify(teamsRequest(teamsToken(), $payload)))->toBeFalse();
})->with([
    'missing' => [null],
    'array' => [['msteams']],
    'integer' => [1],
]);

it('rejects activities from another tenant', function (): void {
    $payload = payload('teams/personal_message');
    $payload['conversation']['tenantId'] = 'tenant-2';
    $payload['channelData']['tenant']['id'] = 'tenant-2';

    expect($this->driver->verify(teamsRequest(teamsToken(), $payload)))->toBeFalse();
});

it('accepts any tenant when the bot is multi-tenant', function (): void {
    $driver = new TeamsDriver(['name' => 'teams', 'driver' => 'teams', 'client_id' => 'app-id']);

    $payload = payload('teams/personal_message');
    $payload['conversation']['tenantId'] = 'tenant-2';

    expect($driver->verify(teamsRequest(teamsToken(), $payload)))->toBeTrue();
});

it('rejects every webhook when no client id is configured', function (): void {
    $driver = new TeamsDriver(['name' => 'teams', 'driver' => 'teams', 'tenant_id' => 'tenant-1']);

    expect($driver->verify(teamsRequest(teamsToken())))->toBeFalse();
});

it('acknowledges a verified Teams webhook through the route', function (): void {
    Bus::fake([HandleInboundEvent::class]);

    Converse::bot('demo')->connection('teams');

    $this->postJson('/converse/demo/teams', payload('teams/personal_message'), [
        'Authorization' => 'Bearer '.teamsToken(),
    ])->assertNoContent();

    $this->postJson('/converse/demo/teams', payload('teams/personal_message'), [
        'Authorization' => 'Bearer '.teamsToken(['aud' => 'nope']),
    ])->assertNotFound();

    Bus::assertDispatchedTimes(HandleInboundEvent::class, 1);
});
