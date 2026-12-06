<?php

declare(strict_types=1);

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Adapter\Driver\StatementInterface;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapter;
use Laminas\Db\Extra\Result\ResultSetWrapper;
use Laminas\Db\Extra\Sql\ExtendedSql;
use Laminas\Db\Extra\Sql\Operations\ExtendedInsert;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Exception\InvalidArgumentException;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\TableIdentifier;
use Tests\ReflectionAccessor;

describe('ExtendedInsert', function () {
    beforeEach(function () {
        $this->platform = mock(PlatformInterface::class);

        $this->adapter = mock(AdapterInterface::class);
        $this->adapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $this->result = mock(ResultInterface::class);
        $this->insert = new ExtendedInsert();
    });

    afterEach(function () {
        Mockery::close();
    });

    describe('base functionality', function () {
        it('constructs with prefix', function () {
            $insert = new ExtendedInsert('test', 'prefix_');

            expect($insert)->toBeInstanceOf(ExtendedInsert::class);
        });

        it('adds prefix to string table in into', function () {
            $insert = new ExtendedInsert('test', 'prefix_');
            $result = $insert->into('users');

            expect($result)->toBeInstanceOf(ExtendedInsert::class);

            $reflection    = new ReflectionAccessor($insert);
            $tableProperty = $reflection->getProperty('table');

            expect($tableProperty)->toBe('prefix_users');
        });

        it('does not add prefix when prefix is empty', function () {
            $insert = new ExtendedInsert('test', '');
            $insert->into('users');

            $reflection    = new ReflectionAccessor($insert);
            $tableProperty = $reflection->getProperty('table');

            expect($tableProperty)->toBe('users');
        });

        it('supports TableIdentifier with prefix in into and executeInsert', function () {
            $insert = new ExtendedInsert(new TableIdentifier('users', 'app'), 'prefix_');
            $insert->values(['name' => 'Alice']);

            $this->platform->shouldReceive('getName')->andReturn('MySQL');
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "`$id`");
            $this->platform->shouldReceive('getIdentifierSeparator')->andReturn('.');

            $statement = mock(StatementInterface::class);
            $statement->shouldReceive('execute')->once()->andReturn($this->result);

            $this->adapter->shouldReceive('createStatement')
                ->once()
                ->with('INSERT INTO `app`.`prefix_users` (`name`) VALUES (?)', ['Alice'])
                ->andReturn($statement);

            expect($insert->executeInsert($this->adapter))->toBe($this->result);
        });
    });

    describe('executeBatchInsert', function () {
        it('returns empty result for empty batch array', function () {
            $insert = new ExtendedInsert();
            $insert->into('test_table');

            $this->adapter->shouldReceive('query')
                ->once()
                ->with('SELECT 1 WHERE 0 = 1', [])
                ->andReturn($this->result);

            $result = $insert->batch([])->executeBatch($this->adapter);

            expect($result)->toBe($this->result);
        });

        it('executes batch INSERT for MySQL', function () {
            $batchData = [
                ['id' => 1, 'name' => 'John Doe', 'email' => 'john@example.com'],
                ['id' => 2, 'name' => 'Jane Doe', 'email' => 'jane@example.com'],
            ];

            $this->insert->into('test_table');

            $this->platform->shouldReceive('getName')->andReturn('MySQL');
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "`$id`");

            $this->adapter->shouldReceive('query')
                ->once()
                ->with(
                    /** @lang text */
                    'INSERT INTO `test_table` (`id`,`name`,`email`) VALUES (?,?,?),(?,?,?)',
                    [1, 'John Doe', 'john@example.com', 2, 'Jane Doe', 'jane@example.com']
                )
                ->andReturn($this->result);

            $result = $this->insert->batch($batchData)->executeBatch($this->adapter);

            expect($result)->toBe($this->result);
        });

        it('executes batch INSERT for PostgreSQL', function () {
            $batchData = [
                ['id' => 1, 'name' => 'John Doe', 'email' => 'john@example.com'],
                ['id' => 2, 'name' => 'Jane Doe', 'email' => 'jane@example.com'],
            ];

            $this->insert->into('test_table');

            $this->platform->shouldReceive('getName')->andReturn('PostgreSQL');
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "\"$id\"");

            $this->adapter->shouldReceive('query')
                ->once()
                ->with(
                    /** @lang text */
                    'INSERT INTO "test_table" ("id","name","email") VALUES (?,?,?),(?,?,?)',
                    [1, 'John Doe', 'john@example.com', 2, 'Jane Doe', 'jane@example.com']
                )
                ->andReturn($this->result);

            $result = $this->insert->batch($batchData)->executeBatch($this->adapter);

            expect($result)->toBe($this->result);
        });

        it('returns ResultSetWrapper for PostgreSQL batch when returning is set', function () {
            $batchData = [
                ['id' => 1, 'name' => 'John Doe'],
                ['id' => 2, 'name' => 'Jane Doe'],
            ];

            $this->insert->into('test_table');
            $this->insert->setReturning(['id', 'name']);

            $this->platform->shouldReceive('getName')->andReturn('PostgreSQL');
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "\"$id\"");

            $resultSet = mock(ResultSet::class);

            $this->adapter->shouldReceive('query')
                ->once()
                ->andReturnUsing(function ($sql, $params) use ($resultSet) {
                    expect($sql)->toContain('RETURNING');

                    return $resultSet;
                });

            $result = $this->insert->batch($batchData)->executeBatch($this->adapter);

            expect($result)->toBeInstanceOf(ResultSetWrapper::class);
        });

        it('wraps ResultSet for empty batch and resets batch mode', function () {
            $insert    = new ExtendedInsert('test_table');
            $resultSet = new ResultSet();

            $this->adapter->shouldReceive('query')
                ->once()
                ->with('SELECT 1 WHERE 0 = 1', [])
                ->andReturn($resultSet);

            $result = $insert->batch([])->executeBatch($this->adapter);

            expect($result)->toBeInstanceOf(ResultSetWrapper::class)
                ->and($insert->isBatch())->toBeFalse();
        });

        it('normalizes non-zero-indexed batch arrays and mismatched key order', function () {
            $batchData = [
                2 => ['id' => 1, 'name' => 'John'],
                5 => ['name' => 'Jane', 'id' => 2],
            ];

            $this->insert->into('test_table');

            $this->platform->shouldReceive('getName')->andReturn('MySQL');
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "`$id`");

            $this->adapter->shouldReceive('query')
                ->once()
                ->with(
                    /** @lang text */
                    'INSERT INTO `test_table` (`id`,`name`) VALUES (?,?),(?,?)',
                    [1, 'John', 2, 'Jane']
                )
                ->andReturn($this->result);

            $result = $this->insert->batch($batchData)->executeBatch($this->adapter);

            expect($result)->toBe($this->result);
        });

        it('keeps a failed batch available for retry', function (bool $replace) {
            $adapter = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
            $sql     = new ExtendedSql($adapter);
            $batch   = ($replace ? $sql->replace('items') : $sql->insert('items'))
                ->batch([['id' => 1], ['id' => 2]]);

            expect(fn() => $sql->execute($batch))->toThrow(PDOException::class)
                ->and($batch->isBatch())->toBeTrue();

            $adapter->query('CREATE TABLE items (id INTEGER PRIMARY KEY)', Adapter::QUERY_MODE_EXECUTE);

            expect($sql->execute($batch)->getAffectedRows())->toBe(2)
                ->and($batch->isBatch())->toBeFalse();
        })->with(['INSERT' => [false], 'REPLACE' => [true]]);

        it('throws exception for invalid batch rows', function (array $batchData, string $expectedMessage) {
            $this->insert->into('test_table')->batch($batchData);

            expect(fn() => $this->insert->executeBatch($this->adapter))
                ->toThrow(InvalidArgumentException::class, $expectedMessage);
        })->with([
            'empty row'          => [[[]], 'Batch rows must be non-empty arrays'],
            'mismatched count'   => [[['id' => 1, 'name' => 'A'], ['id' => 2]], 'All batch rows must have the same columns'],
            'missing column key' => [[['id' => 1, 'name' => 'A'], ['id' => 2, 'title' => 'B']], "Missing column 'name' in batch row"],
        ]);
    });

    describe('executeInsert', function () {
        it('executes INSERT with placeholders', function () {
            $this->insert->into('test_table');
            $this->insert->columns(['id', 'name', 'email']);
            $this->insert->values([1, 'John Doe', 'john@example.com']);

            $this->platform->shouldReceive('getName')->andReturn('MySQL');
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "`$id`");

            $statement = mock(AdapterInterface::class);

            $this->adapter->shouldReceive('createStatement')
                ->once()
                ->with(
                    'INSERT INTO `test_table` (`id`,`name`,`email`) VALUES (?,?,?)',
                    [1, 'John Doe', 'john@example.com']
                )
                ->andReturn($statement);

            $statement->shouldReceive('execute')->andReturn($this->result);

            $result = $this->insert->executeInsert($this->adapter);

            expect($result)->toBe($this->result);
        });

        it('includes RETURNING on MariaDB for single insert', function () {
            $insert = new ExtendedInsert('test_table', returning: 'id');
            $insert->values(['name' => 'Maria']);

            $platform = mock(PlatformInterface::class);
            $platform->shouldReceive('getName')->andReturn('MySQL');
            $platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "`$id`");

            $statement = mock(Laminas\Db\Adapter\Driver\StatementInterface::class);
            $statement->shouldReceive('execute')->once()->andReturn($this->result);

            $adapter = mock(ExtendedAdapter::class);
            $adapter->shouldReceive('getPlatform')->andReturn($platform);
            $adapter->shouldReceive('getVersion')->andReturn('11.8.0-MariaDB');
            $adapter->shouldReceive('createStatement')
                ->once()
                ->with(
                    'INSERT INTO `test_table` (`name`) VALUES (?) RETURNING `id`',
                    ['Maria']
                )
                ->andReturn($statement);

            expect($insert->executeInsert($adapter))->toBe($this->result);
        });

        it('skips the database version lookup when RETURNING is unused or unsupported', function ($platformName, $returning) {
            $insert = (new ExtendedInsert('test_table', returning: $returning))->values(['name' => 'Alice']);

            $this->platform->shouldReceive('getName')->andReturn($platformName);
            $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => '"' . $id . '"');

            $statement = mock(StatementInterface::class);
            $statement->shouldReceive('execute')->once()->andReturn($this->result);

            $adapter = mock(ExtendedAdapter::class);
            $adapter->shouldReceive('getPlatform')->andReturn($this->platform);
            $adapter->shouldNotReceive('getVersion');
            $adapter->shouldReceive('createStatement')->once()
                ->with('INSERT INTO "test_table" ("name") VALUES (?)', ['Alice'])
                ->andReturn($statement);

            expect($insert->executeInsert($adapter))->toBe($this->result);
        })->with([['MySQL', null], ['MySQL', []], ['SQLServer', 'id']]);

        it('throws exception when table or columns are missing in executeInsert', function () {
            expect(fn() => (new ExtendedInsert())->executeInsert($this->adapter))
                ->toThrow(InvalidArgumentException::class, 'Table name must be specified for INSERT');

            expect(fn() => (new ExtendedInsert('test_table'))->executeInsert($this->adapter))
                ->toThrow(InvalidArgumentException::class, 'Columns and values must be specified for INSERT');
        });

        it('executes single insert with Expression, INSERT SELECT, and RETURNING on real SQLite', function () {
            $adapter = new ExtendedAdapter([
                'driver'   => 'Pdo_Sqlite',
                'database' => ':memory:',
                'prefix'   => 'smf_',
            ]);

            $adapter->query(/** @lang text */ 'CREATE TABLE smf_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, score INTEGER)', Adapter::QUERY_MODE_EXECUTE);
            $adapter->query(/** @lang text */ 'CREATE TABLE smf_src (name TEXT, score INTEGER)', Adapter::QUERY_MODE_EXECUTE);
            $adapter->query(/** @lang text */ "INSERT INTO smf_src (name, score) VALUES ('FromSelect', 99)", Adapter::QUERY_MODE_EXECUTE);

            $sql = new ExtendedSql($adapter);

            $exprInsert = $sql->insert('items', 'id')->values([
                'name'  => 'ExprItem',
                'score' => new Expression('10 + 5'),
            ]);

            $exprResult = $sql->execute($exprInsert);
            expect($exprResult->getGeneratedValue('id'))->toBe(1);

            $select       = (new Select('smf_src'))->columns(['name', 'score']);
            $selectInsert = $sql->insert('items', 'id')->columns(['name', 'score'])->select($select);
            $selectResult = $sql->execute($selectInsert);
            expect($selectResult->getGeneratedValue('id'))->toBe(2);

            $emptyBatchResult = $sql->execute($sql->insert('items', 'id')->batch([]));
            expect($emptyBatchResult->getGeneratedValues('id'))->toBe([]);
        });
    });

    describe('returning in constructor', function () {
        it('sets returning from constructor', function () {
            $insert = new ExtendedInsert('test', 'prefix_', ['id', 'name']);

            $reflection        = new ReflectionAccessor($insert);
            $returningProperty = $reflection->getProperty('returning');

            expect($returningProperty)->toBe(['id', 'name']);
        });

        it('sets returning from constructor as string', function () {
            $insert = new ExtendedInsert('test', 'prefix_', 'id');

            $reflection        = new ReflectionAccessor($insert);
            $returningProperty = $reflection->getProperty('returning');

            expect($returningProperty)->toBe(['id']);
        });
    });
});
