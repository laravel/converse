<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Github\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;
use Symfony\Component\HttpFoundation\Response;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

trait ConfiguresGithubApp
{
    protected const int MANIFEST_TTL = 300;

    public function setup(Setup $setup): void
    {
        $app = $this->currentApp();

        if ($app !== null && confirm("Keep using the {$app['name']} GitHub App?", hint: 'Choose no to create a new one.')) {
            $this->repoint($setup, $app);

            return;
        }

        $created = $this->createApp($setup);

        $setup->writeEnvironment([
            'app_id' => (string) $created['id'],
            'private_key' => Str::replace("\n", '\n', trim((string) $created['pem'])),
            'webhook_secret' => (string) $created['webhook_secret'],
        ]);

        $setup->finish("{$created['name']} is ready.", 'Install it using '.Element::link("{$created['html_url']}/installations/new", 'this link').'.');
    }

    /**
     * @param  array{name: string, slug: string}  $app
     */
    protected function repoint(Setup $setup, array $app): void
    {
        $url = $setup->webhookUrl();

        $setup->writeEnvironment(['webhook_secret' => $setup->webhookSecret()]);

        $this->sendAsApp('PATCH', 'app/hook/config', ['url' => $url, 'content_type' => 'json', 'secret' => $setup->webhookSecret()]);

        $setup->finish("{$app['name']} is ready.", "Mention @{$app['slug']} in an issue to try it.");
    }

    /**
     * @return array{name: string, slug: string}|null
     */
    protected function currentApp(): ?array
    {
        if ($this->token('app_id') === '' || $this->token('private_key') === '') {
            return null;
        }

        try {
            $app = $this->sendAsApp('GET', 'app');
        } catch (DriverException|ConnectionException) {
            return null;
        }

        return ['name' => (string) $app->json('name'), 'slug' => (string) $app->json('slug')];
    }

    /**
     * @return array<string, mixed>
     */
    protected function createApp(Setup $setup): array
    {
        $owner = text(
            label: 'Which organization should own the GitHub App?',
            placeholder: 'laravel',
            hint: 'Leave empty for your personal account.',
            transform: fn (string $owner): string => trim($owner),
        );

        $setup->ensureEnvironmentIsWritable(['app_id', 'private_key', 'webhook_secret']);

        $state = Str::random(40);
        $page = route('converse.github.manifest', ['bot' => $setup->bot()->name(), 'connection' => $setup->connection(), 'state' => $state]);

        $expires = now()->addSeconds(static::MANIFEST_TTL);

        $this->cache()->put($this->manifestCacheKey($state), [...$this->manifest($setup, $owner, $page, $state), 'expires_at' => $expires->getTimestamp()], $expires);

        callout('Create your GitHub App', [
            Element::numberedList([
                'Open '.Element::link($page, 'this page').' within five minutes',
                'Choose Create GitHub App',
            ]),
        ]);

        $code = spin(fn (): ?string => $this->awaitManifestCode($state, $expires), 'Waiting for GitHub...');

        if ($code === null) {
            throw new DriverException('GitHub did not create the app. Run the command again.');
        }

        return (array) $this->request('POST', "app-manifests/{$code}/conversions", [], null)->json();
    }

    public function manifestResponse(Request $request, string $state): Response
    {
        $manifest = $this->cache()->get($this->manifestCacheKey($state));

        abort_unless(is_array($manifest), 404);

        $code = $request->query('code');

        if (! is_string($code) || preg_match('/^[A-Za-z0-9]+$/', $code) !== 1) {
            return response()->view('converse::github.manifest', $manifest);
        }

        $this->cache()->put($this->manifestCacheKey($state), [...$manifest, 'code' => $code], Date::createFromTimestamp((int) ($manifest['expires_at'] ?? 0)));

        return response()->view('converse::github.created');
    }

    /**
     * @return array{action: string, manifest: string}
     */
    protected function manifest(Setup $setup, string $owner, string $page, string $state): array
    {
        return [
            'action' => $this->webUrl($owner === '' ? 'settings/apps/new' : "organizations/{$owner}/settings/apps/new").'?state='.$state,
            'manifest' => (string) json_encode([
                'name' => Str::limit(config('app.name').' '.Str::headline($setup->bot()->name()), 34, ''),
                'url' => $setup->url(),
                'hook_attributes' => ['url' => $setup->webhookUrl(), 'active' => true],
                'redirect_url' => $page,
                'public' => false,
                'default_permissions' => ['issues' => 'write', 'pull_requests' => 'write', 'metadata' => 'read'],
                'default_events' => ['issues', 'issue_comment', 'pull_request', 'pull_request_review_comment'],
            ]),
        ];
    }

    protected function awaitManifestCode(string $state, CarbonInterface $expires): ?string
    {
        try {
            while (now()->isBefore($expires)) {
                $code = $this->cache()->get($this->manifestCacheKey($state))['code'] ?? null;

                if (is_string($code)) {
                    return $code;
                }

                Sleep::for(1)->second();
            }

            return null;
        } finally {
            $this->cache()->forget($this->manifestCacheKey($state));
        }
    }

    protected function manifestCacheKey(string $state): string
    {
        return $this->cacheKey('github-manifest', null, $this->connection(), $state);
    }

    protected function webUrl(string $path): string
    {
        $api = Str::rtrim((string) ($this->config['base_url'] ?? static::BASE_URL), '/');

        return (Str::endsWith($api, '/api/v3') ? Str::beforeLast($api, '/api/v3') : Str::replaceFirst('://api.', '://', $api)).'/'.$path;
    }
}
