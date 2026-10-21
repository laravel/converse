<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Support\CallbackSigner;
use Symfony\Component\HttpFoundation\Response;

class VerifyCallbackSignature
{
    use BuildsCacheKeys;

    public function __construct(protected CallbackSigner $signer, protected Repository $cache) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, int|string $tolerance = 300): Response
    {
        $timestamp = (string) $request->header('Converse-Timestamp');
        $nonce = (string) $request->header('Converse-Nonce');
        $tolerance = (int) $tolerance;

        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= $tolerance, 403);

        abort_unless($this->signer->verify(
            (string) $request->header('Converse-Signature'),
            $timestamp,
            $nonce,
            $request->getContent(),
        ), 403);

        abort_unless($this->cache->add($this->cacheKey('callback-nonce', null, $nonce), true, $tolerance * 2), 403);

        return $next($request);
    }
}
