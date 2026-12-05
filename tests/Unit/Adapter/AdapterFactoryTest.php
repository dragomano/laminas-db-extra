<?php

declare(strict_types=1);

use Laminas\Db\Adapter\Driver\Pdo\Pdo as PdoDriver;
use Laminas\Db\Adapter\Platform\SqlServer;
use Laminas\Db\Adapter\Profiler\Profiler;
use Laminas\Db\Extra\Adapter\AdapterFactory;
use Laminas\Db\Extra\Adapter\ExtendedAdapter;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\Extra\Adapter\ExtendedProfiler;
use Tests\ReflectionAccessor;

describe('AdapterFactory', function () {
    it('creates adapter with default config', function () {
        $adapter = AdapterFactory::create();

        expect($adapter)->toBeInstanceOf(ExtendedAdapterInterface::class)
            ->and($adapter)->toBeInstanceOf(ExtendedAdapter::class);
    });

    it('creates adapter with custom config', function () {
        $adapter = AdapterFactory::create([
            'driver'   => 'Pdo_Pgsql',
            'hostname' => 'localhost',
            'database' => 'testdb',
            'prefix'   => 'test_',
            'username' => 'user',
            'password' => 'pass',
        ]);

        expect($adapter)->toBeInstanceOf(ExtendedAdapter::class);
    });

    it('creates adapter with Pdo_Pgsql driver', function () {
        $adapter = AdapterFactory::create([
            'driver' => 'Pdo_Pgsql',
        ]);

        expect($adapter)->toBeInstanceOf(ExtendedAdapter::class);
    });

    it('creates adapter with Pdo_Sqlite driver', function () {
        $adapter = AdapterFactory::create([
            'driver'   => 'Pdo_Sqlite',
            'database' => ':memory:',
        ]);

        expect($adapter)->toBeInstanceOf(ExtendedAdapter::class);
    });

    it('creates adapter with custom prefix', function () {
        $adapter = AdapterFactory::create([
            'prefix' => 'custom_',
        ]);

        expect($adapter)->toBeInstanceOf(ExtendedAdapter::class);
    });

    it('uses the connected adapter platform when profiling statement values', function () {
        $driver     = new PdoDriver(new PDO('sqlite::memory:'));
        $adapter    = AdapterFactory::create(['driver' => $driver]);
        $profiler   = $adapter->getProfiler();
        $reflection = new ReflectionAccessor($profiler);

        $result = $adapter->query('SELECT :name AS name', ['name' => "O'Reilly"]);

        expect($result->current()['name'])->toBe("O'Reilly")
            ->and($profiler)->toBeInstanceOf(ExtendedProfiler::class)
            ->and($adapter->getConfig()['profiler'])->toBe($profiler)
            ->and($reflection->getProperty('platform'))->toBe($adapter->getPlatform())
            ->and($profiler->getLastProfile()['sql'])->toContain("'O''Reilly'");
    });

    it('uses Laminas platform selection for additional drivers', function () {
        $adapter = AdapterFactory::create(['driver' => 'Pdo_Sqlsrv']);
        $factory = new ReflectionAccessor(AdapterFactory::class);

        expect($adapter->getPlatform())->toBeInstanceOf(SqlServer::class)
            ->and($factory->callMethod('getPlatform', ['Pdo_Sqlsrv']))->toBeInstanceOf(SqlServer::class);
    });

    it('honors explicit profiler settings', function (bool|null $setting) {
        $adapter = AdapterFactory::create(['driver' => 'Pdo_Sqlite', 'profiler' => $setting]);

        expect($adapter->getConfig()['profiler'])->toBe($setting);
        if ($setting === true) {
            expect($adapter->getProfiler()::class)->toBe(Profiler::class);
        } else {
            expect($adapter->getProfiler())->toBeNull();
        }
    })->with([true, false, [null]]);

    it('keeps a custom profiler attached to the adapter and its connection', function () {
        $profiler = new Profiler();
        $adapter  = AdapterFactory::create(['driver' => 'Pdo_Sqlite', 'profiler' => $profiler]);

        expect($adapter->getProfiler())->toBe($profiler)
            ->and($adapter->getDriver()->getConnection()->getProfiler())->toBe($profiler);
    });
});
