<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\User;

interface ProvidesConverseUser
{
    public function toConverseUser(): User;
}
