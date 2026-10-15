<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Converse\Contracts\Drivers\HostsPrivateThreads;
use Laravel\Converse\Contracts\Drivers\SuppliesAgentHistory;

class PrivateThreadDriver extends BareReactingDriver implements HostsPrivateThreads, SuppliesAgentHistory {}
