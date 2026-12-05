<?php

declare(strict_types=1);

use Laminas\Db\Adapter\Driver\AbstractConnection;
use Laminas\Db\Adapter\Driver\ConnectionInterface;
use Laminas\Db\Adapter\Driver\DriverInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapter;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\Extra\Sql\ExtendedSql;
use Laminas\Db\Extra\Sql\Transaction;
use Tests\ReflectionAccessor;

describe('Transaction', function () {
    it('sets connection from adapter in constructor', function () {
        $connection = mock(ConnectionInterface::class);

        $driver = mock(DriverInterface::class);
        $driver->shouldReceive('getConnection')->andReturn($connection);

        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn($driver);

        $transaction      = new ReflectionAccessor(new Transaction($adapter));
        $actualConnection = $transaction->getProperty('connection');

        expect($actualConnection)->toBe($connection);
    });

    it('begins transaction and returns connection', function () {
        $connection = mock(ConnectionInterface::class);
        $connection->shouldReceive('beginTransaction')->andReturn($connection);

        $driver = mock(DriverInterface::class);
        $driver->shouldReceive('getConnection')->andReturn($connection);

        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn($driver);

        $transaction = new Transaction($adapter);
        $result      = $transaction->begin();

        expect($result)->toBe($connection);
    });

    it('rolls back transaction and returns connection', function () {
        $connection = mock(ConnectionInterface::class);
        $connection->shouldReceive('rollback')->andReturn($connection);

        $driver = mock(DriverInterface::class);
        $driver->shouldReceive('getConnection')->andReturn($connection);

        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn($driver);

        $transaction = new Transaction($adapter);
        $result      = $transaction->rollback();

        expect($result)->toBe($connection);
    });

    it('commits transaction and returns connection', function () {
        $connection = mock(ConnectionInterface::class);
        $connection->shouldReceive('commit')->andReturn($connection);

        $driver = mock(DriverInterface::class);
        $driver->shouldReceive('getConnection')->andReturn($connection);

        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn($driver);

        $transaction = new Transaction($adapter);
        $result      = $transaction->commit();

        expect($result)->toBe($connection);
    });

    it('commits a transactional callback and returns its result', function () {
        $adapter     = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $connection  = $adapter->getDriver()->getConnection();
        $transaction = (new ExtendedSql($adapter))->getTransaction();

        expect($connection->isConnected())->toBeFalse();

        $id = $transaction->transactional(function () use ($connection): int {
            $pdo = $connection->getResource();
            $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
            $pdo->exec('INSERT INTO items VALUES (7)');

            return 7;
        });

        $pdo = $connection->getResource();
        expect($id)->toBe(7)
            ->and($pdo->inTransaction())->toBeFalse()
            ->and($pdo->query('SELECT id FROM items')->fetchColumn())->toBe(7);
    });

    it('rolls back callback errors and leaves the connection usable', function () {
        $adapter = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);

        $pdo = $adapter->getDriver()->getConnection()->getResource();
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');

        $transaction = new Transaction($adapter);

        expect(fn() => $transaction->transactional(function () use ($pdo): void {
            $pdo->exec('INSERT INTO items VALUES (7)');

            throw new Error('Callback failed');
        }))->toThrow(Error::class, 'Callback failed');
        expect($pdo->query('SELECT COUNT(*) FROM items')->fetchColumn())->toBe(0)
            ->and($pdo->inTransaction())->toBeFalse()
            ->and($transaction->transactional(fn() => $pdo->exec('INSERT INTO items VALUES (7)')))->toBe(1);
    });

    it('rolls back a failure at commit', function () {
        $adapter = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);

        $pdo = $adapter->getDriver()->getConnection()->getResource();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE child (parent_id INTEGER REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)');

        $transaction = new Transaction($adapter);

        expect(fn() => $transaction->transactional(fn() => $pdo->exec('INSERT INTO child VALUES (1)')))
            ->toThrow(PDOException::class, 'FOREIGN KEY constraint failed');
        expect($pdo->query('SELECT COUNT(*) FROM child')->fetchColumn())->toBe(0)
            ->and($pdo->inTransaction())->toBeFalse();
    });

    it('leaves a transaction already opened on the connection to its owner', function (bool $viaPdo) {
        $adapter    = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $connection = $adapter->getDriver()->getConnection();

        $pdo = $connection->getResource();
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');

        $owner = $viaPdo ? $pdo : $connection;

        $owner->beginTransaction();

        try {
            $pdo->exec('INSERT INTO items VALUES (1)');

            expect(fn() => (new Transaction($adapter))->transactional(fn() => $pdo->exec('INSERT INTO items VALUES (2)')))
                ->toThrow(LogicException::class, 'already active');
            expect($pdo->inTransaction())->toBeTrue()
                ->and($pdo->query('SELECT id FROM items')->fetchAll(PDO::FETCH_COLUMN))->toBe([1]);
        } finally {
            $owner->rollback();
        }
    })->with([true, false]);

    it('preserves the original error when rollback fails', function () {
        $connection = mock(AbstractConnection::class);
        $connection->shouldReceive('inTransaction')->andReturn(false, true);
        $connection->shouldReceive('beginTransaction')->once()->andReturnSelf();
        $connection->shouldReceive('rollback')->once()->andThrow(new RuntimeException('Connection lost'));

        $driver = mock(DriverInterface::class);
        $driver->shouldReceive('getConnection')->andReturn($connection);

        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn($driver);

        $transaction = new Transaction($adapter);
        $error       = new Error('Callback failed');

        expect(fn() => $transaction->transactional(fn() => throw $error))
            ->toThrow(function (RuntimeException $exception) use ($error): void {
                expect($exception->getMessage())->toBe('Transaction rollback failed: Connection lost')
                    ->and($exception->getPrevious())->toBe($error);
            });
    });

    it('rejects a connection whose transaction state cannot be checked', function () {
        $connection = mock(ConnectionInterface::class);
        $connection->shouldNotReceive('beginTransaction');

        $driver = mock(DriverInterface::class);
        $driver->shouldReceive('getConnection')->andReturn($connection);

        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn($driver);

        expect(fn() => (new Transaction($adapter))->transactional(fn() => null))
            ->toThrow(LogicException::class, 'does not expose its transaction state');
    });
});
