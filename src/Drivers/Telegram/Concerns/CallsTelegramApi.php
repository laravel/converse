<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram\Concerns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Throwable;

trait CallsTelegramApi
{
    protected function fileUrl(string $path): string
    {
        $token = $this->token('bot_token');
        $encoded = collect(explode('/', $path))->map(rawurlencode(...))->implode('/');

        return "https://api.telegram.org/file/bot{$token}/{$encoded}";
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function apiWithFile(string $method, array $params, string $field, Attachment $attachment): array
    {
        $token = $this->token('bot_token');

        try {
            $response = Http::timeout((int) config('converse.attachments.timeout'))
                ->setHandler($this->handler())
                ->attach($field, $attachment->contents(), $attachment->label())
                ->post("https://api.telegram.org/bot{$token}/{$method}", $params)
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($method, $requestException);
        } catch (ConnectionException $exception) {
            throw $this->scrubbed($exception);
        }

        return (array) $response->json('result', []);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function apiWithMarkdown(string $method, array $params, ?string $plainText = null): array
    {
        try {
            return $this->api($method, $params);
        } catch (DriverRequestException $driverRequestException) {
            if (! isset($params['parse_mode']) || ! Str::contains(Str::lower((string) $driverRequestException->response()->json('description')), ['parse entities', "can't find end"])) {
                throw $driverRequestException;
            }

            if ($params['parse_mode'] === 'HTML') {
                $params['text'] = html_entity_decode(strip_tags((string) ($params['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif ($plainText !== null) {
                $params['text'] = $plainText;
            }

            unset($params['parse_mode']);

            return $this->api($method, $params);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function api(string $method, array $params): array
    {
        $token = $this->token('bot_token');

        try {
            $response = Http::timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->asJson()
                ->post("https://api.telegram.org/bot{$token}/{$method}", $params)
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($method, $requestException);
        } catch (ConnectionException $exception) {
            throw $this->scrubbed($exception);
        }

        return (array) $response->json('result', []);
    }

    protected function rejected(string $method, RequestException $requestException): DriverRequestException
    {
        return new DriverRequestException($this->scrub(sprintf(
            'Telegram API call [%s] failed with status [%d] and error [%s].',
            $method,
            $requestException->response->status(),
            (string) $requestException->response->json('description', 'unknown error'),
        )), $requestException->response);
    }

    protected function scrubbed(Throwable $throwable): Throwable
    {
        $message = $this->scrub($throwable->getMessage());

        return match (true) {
            $message === $throwable->getMessage() => $throwable,
            $throwable instanceof ConnectionException => new ConnectionException($message),
            default => new DriverException($message),
        };
    }

    protected function scrub(string $message): string
    {
        $token = $this->token('bot_token');

        return $token === '' ? $message : str_replace($token, '[redacted]', $message);
    }
}
