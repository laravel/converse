<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Converse\Support\CallbackSigner;
use Symfony\Component\HttpFoundation\Response;

class VerifyCallbackSignature
{
    public function __construct(protected CallbackSigner $signer) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, int|string $tolerance = 300): Response
    {
        $timestamp = (string) $request->header('Converse-Timestamp');

        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= (int) $tolerance, 403);

        abort_unless($this->signer->verify(
            (string) $request->header('Converse-Signature'),
            $timestamp,
            (string) $request->header('Converse-Nonce'),
            $request->getContent(),
        ), 403);

        return $next($request);
    }
}
