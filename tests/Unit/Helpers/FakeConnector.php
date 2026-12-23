<?php

namespace Tests\Unit\Helpers;

use Illuminate\Database\Connectors\ConnectorInterface;
use PDO;

/**
 * Connector that opens a FakePDO instead of a server connection, and keeps the configuration it was given.
 */
class FakeConnector implements ConnectorInterface
{
    /** @var list<array<string, mixed>> Every configuration connect() was called with, in order. */
    public array $configs = [];

    public function connect(array $config): PDO
    {
        $this->configs[] = $config;

        return new FakePDO();
    }
}
