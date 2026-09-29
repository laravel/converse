<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

class HandlerBinding
{
    /**
     * @param  class-string  $class
     */
    public function __construct(protected string $class, protected string $method) {}

    /**
     * @return class-string
     */
    public function class(): string
    {
        return $this->class;
    }

    public function method(): string
    {
        return $this->method;
    }
}
