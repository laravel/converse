<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.phone_number_id', '106540352242922');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.verify_token', 'verify-me');

    $this->driver = Converse::connection('whatsapp');
});

function whatsappSignedRequest(array $payload = [], ?string $secret = 'app-secret'): Request
{
    $body = (string) json_encode($payload === [] ? payload('whatsapp/text_message') : $payload);

    return Request::create('/converse/demo/whatsapp', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, (string) $secret),
    ], content: $body);
}

function whatsappChallengeRequest(string $token = 'verify-me', string $challenge = '1158201444'): Request
{
    return Request::create('/converse/demo/whatsapp', 'GET', [
        'hub_mode' => 'subscribe',
        'hub_verify_token' => $token,
        'hub_challenge' => $challenge,
    ]);
}

it('accepts a request signed with the app secret', function (): void {
    expect($this->driver->verify(whatsappSignedRequest()))->toBeTrue();
});

it('rejects forged signatures and missing secrets', function (): void {
    expect($this->driver->verify(whatsappSignedRequest(secret: 'wrong')))->toBeFalse()
        ->and(new WhatsAppDriver([
            'name' => 'whatsapp',
            'driver' => 'whatsapp',
            'app_secret' => '',
            'verify_token' => 'verify-me',
        ])->verify(whatsappSignedRequest()))->toBeFalse();
});

it('answers Meta verify challenges inline without queueing', function (): void {
    Bus::fake([HandleInboundEvent::class]);
    Converse::bot('support', MessageHandler::class)->connection('whatsapp');

    $this->get('/converse/support/whatsapp?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=1158201444')
        ->assertOk()
        ->assertSee('1158201444', false);

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects verify challenges with the wrong token', function (): void {
    expect($this->driver->verify(whatsappChallengeRequest('wrong')))->toBeFalse();

    Converse::bot('support', MessageHandler::class)->connection('whatsapp');

    $this->get('/converse/support/whatsapp?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=1158201444')
        ->assertNotFound();
});

it('queues signed inbound messages through the webhook route', function (): void {
    Bus::fake([HandleInboundEvent::class]);
    Converse::bot('support', MessageHandler::class)->connection('whatsapp');

    $body = (string) json_encode(payload('whatsapp/text_message'));

    $this->call('POST', '/converse/support/whatsapp', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
    ], content: $body)->assertNoContent();

    Bus::assertDispatched(HandleInboundEvent::class);
});
