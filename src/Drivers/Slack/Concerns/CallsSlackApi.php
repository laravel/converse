<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack\Concerns;

use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverException;

trait CallsSlackApi
{
    protected const int PER_PAGE = 200;

    /**
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, array<string, mixed>>
     */
    protected function paginate(string $method, array $parameters, string $key, int $limit = PHP_INT_MAX): Generator
    {
        $cursor = null;
        $seen = [];

        do {
            $result = $this->api($method, Arr::whereNotNull([
                ...$parameters,
                'limit' => min($limit, static::PER_PAGE),
                'cursor' => $cursor,
            ]), asForm: true);

            foreach ((array) ($result[$key] ?? []) as $item) {
                if (is_array($item)) {
                    yield $item;

                    if (--$limit === 0) {
                        return;
                    }
                }
            }

            $seen[$cursor ?? ''] = true;
            $cursor = (string) data_get($result, 'response_metadata.next_cursor', '');
        } while ($cursor !== '' && ! isset($seen[$cursor]));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params, bool $asForm = false): array
    {
        $request = Http::withToken($this->token('bot_token'))
            ->timeout(static::API_TIMEOUT)
            ->setHandler($this->handler());

        $response = ($asForm ? $request->asForm() : $request->asJson())
            ->post("https://slack.com/api/{$method}", $params)
            ->throw()
            ->json();

        if (! is_array($response) || ($response['ok'] ?? false) !== true) {
            throw new DriverException(sprintf(
                'Slack API call [%s] failed with error [%s].',
                $method,
                is_array($response) ? ($response['error'] ?? 'unknown error') : 'invalid response',
            ));
        }

        return $response;
    }
}
