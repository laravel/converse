<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Illuminate\Auth\GenericUser;
use Laravel\Converse\User;

class NamedWebUser extends GenericUser
{
    public function toConverseUser(): User
    {
        return new User(id: "user-{$this->getAuthIdentifier()}", name: 'Test User', username: 'test');
    }
}
