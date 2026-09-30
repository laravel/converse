<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\Drivers\IssuesWebhookSecrets;
use Laravel\Converse\Drivers\Terminal\TerminalDriver;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    $this->environment = sys_get_temp_dir().'/converse-env-'.Str::random(8);

    File::makeDirectory($this->environment);
    File::put($this->environment.'/.env', "APP_KEY=base64:key\nTELEGRAM_WEBHOOK_SECRET=\nQUEUE_CONNECTION=sync\n");

    $this->app->useEnvironmentPath($this->environment);
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

function envContents(): string
{
    return File::get(test()->environment.'/.env');
}

it('writes a generated secret to the existing environment variable', function (): void {
    $this->artisan('converse:webhook-secret', ['connection' => 'telegram'])->assertSuccessful();

    expect(envContents())
        ->toMatch('/^TELEGRAM_WEBHOOK_SECRET=[A-Za-z0-9]{64}$/m')
        ->toContain('APP_KEY=base64:key')
        ->toContain('QUEUE_CONNECTION=sync');
});

it('appends the environment variable when it is absent', function (): void {
    config()->set('converse.connections.telegram-support', ['driver' => 'telegram']);

    $this->artisan('converse:webhook-secret', ['connection' => 'telegram-support'])->assertSuccessful();

    expect(envContents())
        ->toMatch('/^TELEGRAM_SUPPORT_WEBHOOK_SECRET=[A-Za-z0-9]{64}$/m')
        ->toContain('TELEGRAM_WEBHOOK_SECRET=');
});

it('writes the environment variable given to it', function (): void {
    $this->artisan('converse:webhook-secret', ['connection' => 'telegram', '--env' => 'TELEGRAM_HR_WEBHOOK_SECRET'])
        ->assertSuccessful();

    expect(envContents())
        ->toMatch('/^TELEGRAM_HR_WEBHOOK_SECRET=[A-Za-z0-9]{64}$/m')
        ->toContain("TELEGRAM_WEBHOOK_SECRET=\n");
});

it('shows a generated secret without changing the environment file', function (): void {
    $before = envContents();

    expect(Artisan::call('converse:webhook-secret', ['connection' => 'telegram', '--show' => true]))->toBe(0)
        ->and(envContents())->toBe($before)
        ->and(trim(Artisan::output()))->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and(config('converse.connections.telegram.webhook_secret'))->toBeNull();
});

it('makes the generated secret available to the connection', function (): void {
    $this->artisan('converse:webhook-secret', ['connection' => 'telegram'])->assertSuccessful();

    expect(config()->string('converse.connections.telegram.webhook_secret'))
        ->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and(envContents())->toContain(config()->string('converse.connections.telegram.webhook_secret'));
});

it('replaces an existing secret and warns about registering it', function (): void {
    config()->set('converse.connections.telegram.webhook_secret', 'shh');

    $this->artisan('converse:webhook-secret', ['connection' => 'telegram', '--force' => true])
        ->expectsOutputToContain('Register the new secret with the platform')
        ->assertSuccessful();

    expect(envContents())->toMatch('/^TELEGRAM_WEBHOOK_SECRET=[A-Za-z0-9]{64}$/m');
});

it('refuses to replace a secret in production without being forced', function (): void {
    config()->set('converse.connections.telegram.webhook_secret', 'shh');

    $this->app['env'] = 'production';

    $before = envContents();

    $this->artisan('converse:webhook-secret', ['connection' => 'telegram'])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    expect(envContents())->toBe($before);
});

it('refuses to generate a secret Slack issues itself', function (): void {
    $before = envContents();

    $this->artisan('converse:webhook-secret', ['connection' => 'slack'])
        ->expectsOutputToContain('Slack issues its own signing secret')
        ->assertFailed();

    expect(envContents())->toBe($before);
});

it('refuses to generate a secret an extended driver issues itself', function (): void {
    Converse::extend('acme', fn (): IssuesWebhookSecrets => new class(['name' => 'acme']) extends TerminalDriver implements IssuesWebhookSecrets
    {
        public function verify(Request $request): bool
        {
            return true;
        }

        public function webhookSecretHint(): string
        {
            return 'Acme issues its own secret.';
        }
    });

    config()->set('converse.connections.acme', ['driver' => 'acme']);

    $this->artisan('converse:webhook-secret', ['connection' => 'acme'])
        ->expectsOutputToContain('Acme issues its own secret.')
        ->assertFailed();
});

it('refuses connections that are not defined', function (): void {
    $before = envContents();

    $this->artisan('converse:webhook-secret', ['connection' => 'nope'])
        ->expectsOutputToContain('is not defined')
        ->assertFailed();

    expect(envContents())->toBe($before);
});

it('reports a missing environment file', function (): void {
    File::delete($this->environment.'/.env');

    $this->artisan('converse:webhook-secret', ['connection' => 'telegram'])
        ->expectsOutputToContain('No environment file was found')
        ->assertFailed();
});

it('reports an environment file it could not write', function (): void {
    File::partialMock()->shouldReceive('put')->once()->andReturn(false);

    $this->artisan('converse:webhook-secret', ['connection' => 'telegram'])
        ->expectsOutputToContain('Unable to write the environment file')
        ->assertFailed();

    expect(config('converse.connections.telegram.webhook_secret'))->toBeNull();
});

it('refuses an environment variable name that would corrupt the file', function (): void {
    $before = envContents();

    $this->artisan('converse:webhook-secret', ['connection' => 'telegram', '--env' => "FOO\nBAR"])
        ->expectsOutputToContain('must name a valid environment variable')
        ->assertFailed();

    expect(envContents())->toBe($before);
});
