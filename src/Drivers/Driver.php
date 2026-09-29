<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers;

use Closure;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\Drivers\Driver as DriverContract;
use Laravel\Converse\Drivers\Concerns\RendersApprovalCards;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;
use Throwable;

abstract class Driver implements DriverContract
{
    use RendersApprovalCards;

    protected const int DOWNLOAD_CHUNK_BYTES = 8192;

    protected const int API_TIMEOUT = 30;

    protected ?CurlHandler $handler = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(protected array $config) {}

    public function connection(): string
    {
        return (string) ($this->config['name'] ?? '');
    }

    public function platform(): string
    {
        return (string) ($this->config['driver'] ?? $this->connection());
    }

    public function mention(User|string $user): Markdown
    {
        return Markdown::make($this->userId($user));
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function forThread(Thread $thread, Closure $callback): mixed
    {
        return Container::getInstance()->make(ThreadContext::class)->for($thread, $callback);
    }

    protected function handler(): CurlHandler
    {
        return $this->handler ??= new CurlHandler;
    }

    protected function token(string $configKey): string
    {
        return (string) ($this->config[$configKey] ?? '');
    }

    protected function userId(User|string $user): string
    {
        return $user instanceof User ? $user->id() : $user;
    }

    /**
     * @param  array<int, string>  $hosts
     */
    protected function trusted(string $url, array $hosts): bool
    {
        $parts = parse_url($url);

        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])) {
            return false;
        }

        $host = Str::lower($parts['host']);

        return array_any($hosts, fn (string $pattern): bool => Str::is(Str::lower($pattern), $host));
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function fetch(string $url, array $headers, int $maxBytes, int $timeout): string
    {
        return $this->read($this->request($url, $headers, $maxBytes, $timeout), $maxBytes);
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function request(string $url, array $headers, int $maxBytes, int $timeout): Response
    {
        $exceeded = false;

        try {
            $response = Http::withHeaders($headers)
                ->withoutRedirecting()
                ->timeout(max(1, $timeout))
                ->withOptions([
                    'stream' => true,
                    'progress' => function (int $downloadTotal, int $downloaded) use ($maxBytes, &$exceeded): bool {
                        // @codeCoverageIgnoreStart
                        return $exceeded = $downloadTotal > $maxBytes || $downloaded > $maxBytes;
                        // @codeCoverageIgnoreEnd
                    },
                ])
                ->setHandler($this->handler())
                ->get($url);
        } catch (Throwable $throwable) {
            throw $exceeded ? new AttachmentTooLargeException : $throwable;
        }

        $response->throw();

        if (! $response->successful()) {
            throw new AttachmentException("The attachment host answered with status [{$response->status()}] instead of file bytes.");
        }

        if ((int) $response->header('Content-Length') > $maxBytes) {
            throw new AttachmentTooLargeException;
        }

        return $response;
    }

    protected function read(Response $response, int $maxBytes): string
    {
        $body = $response->toPsrResponse()->getBody();
        $contents = '';

        while (! $body->eof() && ($chunk = $body->read(static::DOWNLOAD_CHUNK_BYTES)) !== '') {
            $contents .= $chunk;

            if (strlen($contents) > $maxBytes) {
                throw new AttachmentTooLargeException;
            }
        }

        return $contents;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitCommand(string $text): array
    {
        $length = strcspn($text, " \t\n\r\0\x0B");

        return [substr($text, 0, $length), substr($text, $length)];
    }
}
