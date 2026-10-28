<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

use Illuminate\Http\Client\Response;

class RateLimitedException extends DriverRequestException
{
    public function __construct(string $message, Response $response, protected int $retryAfter)
    {
        parent::__construct($message, $response);
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
