<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Adapter;

use Laminas\Db\Adapter\Platform\PlatformInterface;

class AdapterFactory
{
    /** @param array<string, mixed> $config */
    public static function create(array $config = []): ExtendedAdapterInterface
    {
        $baseConfig = [
            'driver'   => 'Pdo_Mysql',
            'hostname' => 'localhost',
            'database' => '',
            'prefix'   => '',
            'username' => '',
            'password' => '',
        ];

        return new ExtendedAdapter(array_merge($baseConfig, $config), enableDefaultProfiler: true);
    }

    protected static function getPlatform(string $driver): PlatformInterface
    {
        return (new ExtendedAdapter(['driver' => $driver]))->getPlatform();
    }
}
