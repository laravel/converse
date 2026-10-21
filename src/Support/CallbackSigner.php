<?php

declare(strict_types=1);

namespace Laravel\Converse\Support;

use Laravel\Converse\Jobs\DeliverActionCallback;

class CallbackSigner
{
    public function sign(string $timestamp, string $nonce, string $body): string
    {
        return 'v1='.hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, $this->secret());
    }

    public function verify(string $signature, string $timestamp, string $nonce, string $body): bool
    {
        return hash_equals($this->sign($timestamp, $nonce, $body), $signature);
    }

    protected function secret(): string
    {
        return DeliverActionCallback::signingSecret();
    }
}
