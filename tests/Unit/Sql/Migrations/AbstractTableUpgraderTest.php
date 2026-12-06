<?php

declare(strict_types=1);

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\ConnectionInterface;
use Laminas\Db\Adapter\Driver\Pdo\Pdo as PdoDriver;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapter;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\Extra\Sql\Columns\AutoIncrementInteger;
use Laminas\Db\Extra\Sql\Columns\MediumInteger;
use Laminas\Db\Extra\Sql\Columns\MediumText;
use Laminas\Db\Extra\Sql\Columns\SmallInteger;
use Laminas\Db\Extra\Sql\Columns\TinyInteger;
use Laminas\Db\Extra\Sql\Columns\UnsignedInteger;
use Laminas\Db\Extra\Sql\ExtendedSql;
use Laminas\Db\Extra\Sql\Migrations\AbstractTableUpgrader;
use Laminas\Db\Extra\Sql\Migrations\SqliteColumnChanger;
use Laminas\Db\Extra\Sql\TransactionInterface;
use Laminas\Db\ResultSet\ResultSetInterface;
use Laminas\Db\Sql\Ddl\Column\Column;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Column\Text;
use Laminas\Db\Sql\Ddl\Column\Varchar;
use Laminas\Db\Sql\SqlInterface;
use Tests\ReflectionAccessor;

describe('AbstractTableUpgrader', function () {
    beforeEach(function () {
        $this->adapter = mock(ExtendedAdapterInterface::class);
        $this->adapter->shouldReceive('getDriver')->andReturn(mock());
        $this->adapter->shouldReceive('getTitle')->andReturn('MySQL')->byDefault();

        $this->platform = mock(PlatformInterface::class);
        $this->platform->shouldReceive('quoteIdentifier')->andReturnUsing(fn($id) => "\"$id\"");
        $this->platform->shouldReceive('quoteValue')->andReturnUsing(fn($v) => "'$v'");

        $this->adapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $this->sql = mock(ExtendedSql::class);
        $this->sql->shouldReceive('getAdapter')->andReturn($this->adapter);

        $this->upgrader = new class ($this->sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };
    });

    afterEach(function () {
        Mockery::close();
    });

    it('defines varchar column correctly', function () {
        $upgrader = new ReflectionAccessor($this->upgrader);

        $column = $upgrader->callMethod('defineColumn', [
            'test_column',
            [
                'type'     => 'varchar',
                'size'     => 100,
                'nullable' => true,
                'default'  => 'default_value',
            ],
        ]);

        expect($column)->toBeInstanceOf(Varchar::class)
            ->and($column->getName())->toBe('test_column');
    });

    it('defines int column correctly', function () {
        $upgrader = new ReflectionAccessor($this->upgrader);

        $column = $upgrader->callMethod('defineColumn', [
            'test_int',
            [
                'type'     => 'int',
                'size'     => 10,
                'nullable' => false,
                'default'  => 0,
            ],
        ]);

        expect($column)->toBeInstanceOf(Integer::class)
            ->and($column->getName())->toBe('test_int');
    });

    it('gets full table name with prefix', function () {
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $upgrader = new ReflectionAccessor($this->upgrader);
        $fullName = $upgrader->callMethod('getFullTableName', ['test_table']);

        expect($fullName)->toBe('smf_test_table');
    });

    it('executes sql query', function () {
        $builder   = mock(SqlInterface::class);
        $sqlString = 'SELECT 1';

        $this->sql->shouldReceive('buildSqlString')->with($builder)->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('executeSql', [$builder]);

        expect(true)->toBeTrue();
    });

    it('adds index', function () {
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $resultMock = mock(ResultSetInterface::class);
        $resultMock->shouldReceive('toArray')->andReturn([]);

        $this->adapter
            ->shouldReceive('query')
            ->with("SHOW INDEX FROM \"smf_old_table\" WHERE Key_name = 'test_index'", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn($resultMock);

        $this->adapter
            ->shouldReceive('query')
            ->with(/** @lang text */ 'CREATE INDEX "test_index" ON "smf_old_table" ("group", "display name")', Adapter::QUERY_MODE_EXECUTE)
            ->once();

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('addIndex', ['test_index', ['group', 'display name']]);

        expect(true)->toBeTrue();
    });

    it('adds prefix index', function () {
        $this->adapter->shouldReceive('getTitle')->andReturn('mysql');
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $resultMock = mock(ResultSetInterface::class);
        $resultMock->shouldReceive('toArray')->andReturn([]);

        $this->adapter->shouldReceive('query')
            ->with("SHOW INDEX FROM \"smf_old_table\" WHERE Key_name = 'test_index'", Adapter::QUERY_MODE_EXECUTE)
            ->once()->andReturn($resultMock);
        $this->adapter->shouldReceive('query')
            ->with('CREATE INDEX "test_index" ON "smf_old_table" ("group"(10))', Adapter::QUERY_MODE_EXECUTE)
            ->once();

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('addPrefixIndex', ['test_index', 'group', 10]);

        expect(true)->toBeTrue();
    });

    it('renames table', function () {
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->adapter
            ->shouldReceive('query')
            ->with(/** @lang text */ 'ALTER TABLE "smf_old_table" RENAME TO "smf_new_table"', Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('renameTable', ['new_table']);

        expect(true)->toBeTrue();
    });

    it('alters column by adding', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'test_column')->andReturn(false);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $sqlString = /** @lang text */ 'ALTER TABLE smf_old_table ADD test_column VARCHAR(255) NOT NULL';
        $this->sql->shouldReceive('buildSqlString')->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['add', 'test_column', ['type' => 'varchar']]);

        expect(true)->toBeTrue();
    });

    it('alters column by changing', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'old_column')->andReturn(false);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $sqlString = /** @lang text */ 'ALTER TABLE smf_old_table CHANGE old_column new_column INT(11) NOT NULL DEFAULT 0';
        $this->sql->shouldReceive('buildSqlString')->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['change', 'old_column', ['type' => 'int'], 'new_column']);

        expect(true)->toBeTrue();
    });

    it('alters column by dropping', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'test_column')->andReturn(false);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $sqlString = /** @lang text */ 'ALTER TABLE smf_old_table DROP COLUMN test_column';
        $this->sql->shouldReceive('buildSqlString')->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['drop', 'test_column']);

        expect(true)->toBeTrue();
    });

    it('does not alter column if it exists', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'test_column')->andReturn(true);
        $this->sql->shouldNotReceive('buildSqlString');
        $this->adapter->shouldNotReceive('query');

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['add', 'test_column']);

        expect(true)->toBeTrue();
    });

    it('defines column with default value', function () {
        $upgrader = new ReflectionAccessor($this->upgrader);

        $column = $upgrader->callMethod('defineColumn', [
            'test_column',
            [
                'type'     => 'varchar',
                'size'     => 100,
                'nullable' => true,
                'default'  => 'test_default',
            ],
        ]);

        expect($column->getDefault())->toBe('test_default');
    });

    it('defines a text column', function () {
        $upgrader = new ReflectionAccessor($this->upgrader);

        $column = $upgrader->callMethod('defineColumn', [
            'text_column',
            [
                'type'     => 'text',
                'nullable' => false,
                'default'  => null,
            ],
        ]);

        expect($column)->toBeInstanceOf(Text::class)
            ->and($column->getName())->toBe('text_column');
    });

    it('drops column in sqlite preserving table prefix and quoting identifiers', function () {
        $this->adapter->shouldReceive('getTitle')->andReturn('SQLite');
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->sql->shouldReceive('getAdapter')->andReturn($this->adapter);

        $transaction = mock(TransactionInterface::class);
        $transaction->shouldReceive('begin')->once()->andReturn(mock(ConnectionInterface::class));
        $transaction->shouldReceive('commit')->once()->andReturn(mock(ConnectionInterface::class));
        $this->sql->shouldReceive('getTransaction')->once()->andReturn($transaction);

        $columnsData = [
            ['name' => 'id', 'type' => 'INTEGER', 'notnull' => 1, 'dflt_value' => null, 'pk' => 1],
            ['name' => 'name', 'type' => 'VARCHAR(255)', 'notnull' => 1, 'dflt_value' => "'1'", 'pk' => 0],
            ['name' => 'status', 'type' => 'INTEGER', 'notnull' => 0, 'dflt_value' => null, 'pk' => 0],
        ];

        $this->adapter->shouldReceive('query')
            ->with('PRAGMA table_info("smf_old_table")', Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator($columnsData));

        $this->adapter->shouldReceive('query')
            ->with("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'smf_old_table'", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([['sql' => 'CREATE TABLE "smf_old_table" ("id" INTEGER NOT NULL PRIMARY KEY, "name" VARCHAR(255) NOT NULL DEFAULT \'1\', "status" INTEGER)']]));

        $this->adapter->shouldReceive('query')
            ->with("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'smf_old_table' AND sql IS NOT NULL", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([]));

        $this->adapter->shouldReceive('query')
            ->with(Mockery::on(function ($sql) {
                if (str_contains($sql, 'CREATE TABLE')) {
                    return str_contains($sql, '"id" INTEGER NOT NULL PRIMARY KEY')
                        && str_contains($sql, '"status" INTEGER');
                }

                if (str_contains($sql, 'INSERT INTO')) {
                    return str_contains($sql, /** @lang text */ 'SELECT "id", "status" FROM "smf_old_table"');
                }

                if (str_contains($sql, 'DROP TABLE')) {
                    return str_contains($sql, /** @lang text */ 'DROP TABLE "smf_old_table"');
                }

                if (str_contains($sql, 'ALTER TABLE')) {
                    return str_contains($sql, 'RENAME TO "smf_old_table"');
                }

                return false;
            }), Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('dropColumnSqlite', ['name']);

        expect(true)->toBeTrue();
    });

    dataset('column definitions', [
        ['test_column', ['type' => 'varchar', 'size' => 100, 'nullable' => true, 'default' => 'default_value'], Varchar::class],
        ['test_int', ['type' => 'int', 'size' => 10, 'nullable' => false, 'default' => 0], Integer::class],
        ['test_content', ['type' => 'mediumtext', 'nullable' => true], MediumText::class],
        ['test_auto_increment', ['type' => 'integer', 'auto_increment' => true], AutoIncrementInteger::class],
        ['test_tinyint', ['type' => 'tinyint', 'size' => 4], TinyInteger::class],
        ['test_smallint', ['type' => 'smallint', 'size' => 6], SmallInteger::class],
        ['test_mediumint', ['type' => 'mediumint', 'size' => 8], MediumInteger::class],
        ['test_unsigned_int', ['type' => 'integer', 'unsigned' => true], UnsignedInteger::class],
        ['custom_column', ['type' => 'custom'], Column::class],
    ]);

    it('defines columns correctly', function ($columnName, $params, $expectedClass) {
        $upgrader = new ReflectionAccessor($this->upgrader);

        $column = $upgrader->callMethod('defineColumn', [$columnName, $params]);

        expect($column)->toBeInstanceOf($expectedClass)
            ->and($column->getName())->toBe($columnName);
    })->with('column definitions');

    it('does not update table when it does not exist', function () {
        $this->sql->shouldReceive('tableExists')->with('old_table')->andReturn(false);

        $this->upgrader->updateTable();

        expect(true)->toBeTrue();
    });

    it('calls upgrade when table exists', function () {
        $this->sql->shouldReceive('tableExists')->with('old_table')->andReturn(true);

        $upgrader = new class ($this->sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public bool $upgradeCalled = false;

            public function upgrade(): void
            {
                $this->upgradeCalled = true;
            }
        };

        $upgrader->updateTable();

        expect($upgrader->upgradeCalled)->toBeTrue();
    });

    it('removes integer size for PostgreSQL', function () {
        $builder = mock(SqlInterface::class);
        $sqlString /** @lang text */
            = 'ALTER TABLE test_table ADD COLUMN id INTEGER(11) NOT NULL';

        $postgresAdapter = mock(ExtendedAdapterInterface::class);
        $postgresAdapter->shouldReceive('getDriver')->andReturn(mock());
        $postgresAdapter->shouldReceive('getTitle')->andReturn('PostgreSQL');
        $postgresAdapter->shouldReceive('query')
            ->with(/** @lang text */ 'ALTER TABLE test_table ADD COLUMN id INTEGER NOT NULL', Adapter::QUERY_MODE_EXECUTE);

        $sql = mock(ExtendedSql::class);
        $sql->shouldReceive('getAdapter')->andReturn($postgresAdapter);
        $sql->shouldReceive('buildSqlString')->with($builder)->andReturn($sqlString);

        $upgrader = new class ($sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('executeSql', [$builder]);

        expect(true)->toBeTrue();
    });

    it('removes bigint size for PostgreSQL', function () {
        $builder = mock(SqlInterface::class);
        $sqlString /** @lang text */
            = 'ALTER TABLE test_table ADD COLUMN id BIGINT(20) NOT NULL';

        $postgresAdapter = mock(ExtendedAdapterInterface::class);
        $postgresAdapter->shouldReceive('getDriver')->andReturn(mock());
        $postgresAdapter->shouldReceive('getTitle')->andReturn('PostgreSQL');
        $postgresAdapter->shouldReceive('query')
            ->with(/** @lang text */ 'ALTER TABLE test_table ADD COLUMN id BIGINT NOT NULL', Adapter::QUERY_MODE_EXECUTE);

        $sql = mock(ExtendedSql::class);
        $sql->shouldReceive('getAdapter')->andReturn($postgresAdapter);
        $sql->shouldReceive('buildSqlString')->with($builder)->andReturn($sqlString);

        $upgrader = new class ($sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('executeSql', [$builder]);

        expect(true)->toBeTrue();
    });

    it('renames a column when no new definition is specified', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'old_col')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $this->adapter->shouldReceive('query')->once()
            ->with(/** @lang text */ 'ALTER TABLE "smf_old_table" RENAME COLUMN "old_col" TO "new_col"', Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['change', 'old_col', [], 'new_col']);

        expect(true)->toBeTrue();
    });

    it('does not change column when params empty', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'test_col')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['change', 'test_col', [], 'test_col']);

        expect(true)->toBeTrue();
    });

    it('changes column without rename when names are same', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'col')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->sql->shouldReceive('buildSqlString')->andReturn(/** @lang text */ 'ALTER TABLE smf_old_table CHANGE col INT');
        $this->adapter->shouldReceive('query');

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['change', 'col', ['type' => 'int'], 'col']);

        expect(true)->toBeTrue();
    });

    it('drops existing column', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'test_column')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $sqlString = /** @lang text */ 'ALTER TABLE smf_old_table DROP COLUMN test_column';
        $this->sql->shouldReceive('buildSqlString')->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('alterColumn', ['drop', 'test_column']);

        expect(true)->toBeTrue();
    });

    it('adds column using addColumn method', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'new_column')->andReturn(false);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $sqlString = /** @lang text */ 'ALTER TABLE smf_old_table ADD new_column VARCHAR(255)';
        $this->sql->shouldReceive('buildSqlString')->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('addColumn', ['new_column', ['type' => 'varchar']]);

        expect(true)->toBeTrue();
    });

    it('changes column using changeColumn method', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'old_col')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $sql = 'ALTER TABLE "smf_old_table" CHANGE COLUMN "old_col" "new_col" INTEGER(255) NOT NULL';
        $this->platform->shouldReceive('quoteIdentifierInFragment')->andReturnUsing(fn($id) => "\"$id\"");
        $this->sql->shouldReceive('buildSqlString')->once()->andReturnUsing(fn($ddl) => $ddl->getSqlString($this->platform));
        $this->adapter->shouldReceive('query')->once()->with(
            Mockery::on(fn(string $query): bool => preg_replace('/\s+/', ' ', $query) === $sql),
            Adapter::QUERY_MODE_EXECUTE
        );

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('changeColumn', ['old_col', 'new_col', ['type' => 'int']]);

        expect(true)->toBeTrue();
    });

    it('alters PostgreSQL type, default and nullability before renaming in a transaction', function (bool $fail) {
        $this->adapter->shouldReceive('getTitle')->andReturn('PostgreSQL');
        $this->sql->shouldReceive('columnExists')->with('old_table', 'old_col')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');

        $transaction = mock(TransactionInterface::class);

        $this->sql->shouldReceive('getTransaction')->once()->andReturn($transaction);

        $transaction->shouldReceive('begin')->once()->andReturn(mock(ConnectionInterface::class));
        $transaction->shouldReceive($fail ? 'rollback' : 'commit')->once()->andReturn(mock(ConnectionInterface::class));

        $sql = 'ALTER TABLE "smf_old_table" ALTER COLUMN "old_col" DROP DEFAULT, '
            . 'ALTER COLUMN "old_col" TYPE INTEGER USING CAST("old_col" AS INTEGER), '
            . 'ALTER COLUMN "old_col" DROP NOT NULL, ALTER COLUMN "old_col" SET DEFAULT \'4\'';

        $this->adapter->shouldReceive('query')->once()->with($sql, Adapter::QUERY_MODE_EXECUTE);

        $rename = $this->adapter->shouldReceive('query')->once()->with(
            'ALTER TABLE "smf_old_table" RENAME COLUMN "old_col" TO "new_col"',
            Adapter::QUERY_MODE_EXECUTE
        );

        $upgrade = fn() => (new ReflectionAccessor($this->upgrader))->callMethod(
            'changeColumn',
            ['old_col', 'new_col', ['type' => 'int', 'nullable' => true, 'default' => 4]]
        );

        if ($fail) {
            $rename->andThrow(new RuntimeException('rename failed'));

            expect($upgrade)->toThrow(RuntimeException::class, 'rename failed');
        } else {
            $upgrade();
        }
    })->with([false, true]);

    it('changes a PostgreSQL definition without a rename', function () {
        $this->adapter->shouldReceive('getTitle')->andReturn('PostgreSQL');
        $this->sql->shouldReceive('columnExists')->with('old_table', 'title')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('');

        $this->adapter->shouldReceive('query')->once()->with(
            'ALTER TABLE "old_table" ALTER COLUMN "title" DROP DEFAULT, '
            . 'ALTER COLUMN "title" TYPE TEXT USING CAST("title" AS TEXT), ALTER COLUMN "title" SET NOT NULL',
            Adapter::QUERY_MODE_EXECUTE
        );

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('changeColumn', ['title', 'title', ['type' => 'text']]);

        expect($upgrader->callMethod('defineColumn', ['title', ['type' => 'text']]))->toBeInstanceOf(Text::class);
        expect(fn() => $upgrader->callMethod('changeColumn', ['title', 'title', ['type' => 'auto_increment']]))
            ->toThrow(InvalidArgumentException::class, 'sequence migration');
    });

    describe('changing a definition in SQLite', function () {
        beforeEach(function () {
            $this->sqlite = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:', 'prefix' => 'app_']);
            $this->pdo    = $this->sqlite->getDriver()->getConnection()->getResource();

            $this->change = function (string $old, string $new, array $params): void {
                $upgrader = new class (new ExtendedSql($this->sqlite)) extends AbstractTableUpgrader {
                    protected string $tableName = 'posts';

                    public function upgrade(): void {}
                };

                (new ReflectionAccessor($upgrader))->callMethod('changeColumn', [$old, $new, $params]);
            };
        });

        it('preserves prefixed data, references, a view, index, trigger and generated column', function () {
            $pdo = $this->pdo;
            $pdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE categories (id INTEGER PRIMARY KEY);
            CREATE TABLE app_posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                category INTEGER REFERENCES categories(id),
                [score] TEXT CONSTRAINT nonnull NOT NULL ON CONFLICT FAIL DEFAULT ('2,' || '5')
                    CONSTRAINT valid_score CHECK (length(score) > 0) UNIQUE,
                    _rowid_ INTEGER GENERATED ALWAYS AS (score * 2) STORED
            );
            CREATE TABLE links (post INTEGER REFERENCES app_posts(id));
            CREATE TABLE log (score INTEGER);
            CREATE VIEW v_posts AS SELECT score FROM app_posts;
            CREATE INDEX scores ON app_posts (score DESC);
            CREATE TRIGGER track_score AFTER UPDATE OF score ON app_posts
                BEGIN INSERT INTO log VALUES (NEW.score); END;
            INSERT INTO categories VALUES (1);
            INSERT INTO app_posts (id, category, score) VALUES (20, 1, '4'), (42, 1, '7');
            DELETE FROM app_posts WHERE id = 42;
            INSERT INTO links VALUES (20);
            SQL);

            ($this->change)('score', 'rating', ['type' => 'int', 'nullable' => true, 'default' => 3]);

            expect($pdo->query('SELECT rating, _rowid_ FROM app_posts')->fetch(PDO::FETCH_ASSOC))
                ->toBe(['rating' => 4, '_rowid_' => 8])
                ->and($pdo->query('SELECT * FROM v_posts')->fetchColumn())->toBe(4)
                ->and($pdo->query('PRAGMA index_info(scores)')->fetch(PDO::FETCH_ASSOC)['name'])->toBe('rating')
                ->and($pdo->query('PRAGMA foreign_keys')->fetchColumn())->toBe(1)
                ->and($pdo->query('PRAGMA foreign_key_check')->fetch())->toBeFalse();
            $pdo->exec('INSERT INTO app_posts (category) VALUES (1)');
            expect($pdo->lastInsertId())->toBe('43');
            $pdo->exec('UPDATE app_posts SET rating = 8 WHERE id = 20');
            expect($pdo->query('SELECT GROUP_CONCAT(rating) FROM app_posts ORDER BY id')->fetchColumn())->toBe('8,3')
                ->and($pdo->query('SELECT score FROM log')->fetchColumn())->toBe(8);
            expect(fn() => $pdo->exec('INSERT INTO app_posts (rating) VALUES (8)'))->toThrow(PDOException::class);
        });

        it('rolls back the rename and restores pragmas on incompatible data', function () {
            $this->pdo->exec(<<<'SQL'
            PRAGMA legacy_alter_table = ON;
            CREATE TABLE app_posts (id INTEGER PRIMARY KEY, value TEXT);
            INSERT INTO app_posts VALUES (1, NULL);
            SQL);

            expect(fn() => ($this->change)('value', 'rating', ['type' => 'int']))->toThrow(PDOException::class)
                ->and($this->pdo->query('SELECT value FROM app_posts')->fetchColumn())->toBeNull()
                ->and($this->pdo->query('PRAGMA legacy_alter_table')->fetchColumn())->toBe(1);

            $this->pdo->beginTransaction();

            expect(fn() => ($this->change)('value', 'value', ['type' => 'int']))
                ->toThrow(RuntimeException::class, 'outside an existing transaction');
            $this->pdo->rollBack();
        });

        it('rolls back when a schema query fails in PDO silent mode', function () {
            $pdo = new class ('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]) extends PDO {
                public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
                {
                    if (str_starts_with($query, 'SELECT name, hidden FROM pragma_table_xinfo(')) {
                        $query = 'SELECT value FROM missing_table';
                    }

                    return parent::query($query, $fetchMode, ...$fetchModeArgs);
                }
            };

            $pdo->exec(<<<'SQL'
            PRAGMA legacy_alter_table = ON;
            CREATE TABLE app_posts (id INTEGER PRIMARY KEY, value TEXT);
            INSERT INTO app_posts VALUES (1, 'original');
            SQL);

            $adapter = new ExtendedAdapter(['driver' => new PdoDriver($pdo)]);
            $changer = new SqliteColumnChanger($adapter);

            expect(fn() => $changer->change('app_posts', 'value', new Integer('rating')))
                ->toThrow(RuntimeException::class, 'SQLite query failed: no such table: missing_table')
                ->and($pdo->query('SELECT value FROM app_posts')->fetchColumn())->toBe('original')
                ->and($pdo->query('PRAGMA legacy_alter_table')->fetchColumn())->toBe(1);
        });

        it('rejects a definition that would break an existing foreign key', function () {
            $this->pdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE parent (id TEXT PRIMARY KEY);
            CREATE TABLE app_posts (ref TEXT REFERENCES parent(id));
            INSERT INTO parent VALUES ('004');
            INSERT INTO app_posts VALUES ('004');
            SQL);

            expect(fn() => ($this->change)('ref', 'ref', ['type' => 'integer']))
                ->toThrow(RuntimeException::class, 'violate foreign key constraints')
                ->and($this->pdo->query('SELECT ref FROM app_posts')->fetchColumn())->toBe('004')
                ->and($this->pdo->query('PRAGMA foreign_keys')->fetchColumn())->toBe(1);
        });

        it('changes a bracket-quoted column in a WITHOUT ROWID table', function () {
            $this->pdo->exec("CREATE TABLE app_posts (id INTEGER PRIMARY KEY, [value] TEXT DEFAULT X'0a') WITHOUT ROWID");
            $this->pdo->exec("INSERT INTO app_posts VALUES (1, 'content')");

            ($this->change)('value', 'value', ['type' => 'text', 'default' => 'new default']);

            $this->pdo->exec('INSERT INTO app_posts (id) VALUES (2)');
            expect($this->pdo->query('SELECT value FROM app_posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))
                ->toBe(['content', 'new default']);
        });

        it('rejects missing tables, unknown columns and implicit primary key migrations', function () {
            $this->pdo->exec('CREATE TABLE app_posts (value INTEGER)');

            $changer = new SqliteColumnChanger($this->sqlite);

            expect(fn() => $changer->change('missing', 'value', new Integer('value')))
                ->toThrow(RuntimeException::class, 'require an ordinary table')
                ->and(fn() => $changer->change('app_posts', 'missing', new Integer('missing')))
                ->toThrow(RuntimeException::class, 'column definition was not found')
                ->and(fn() => ($this->change)('value', 'value', ['type' => 'auto_increment']))
                ->toThrow(RuntimeException::class, 'explicit primary key migration');
        });
    });

    it('drops column using dropColumn method for MySQL', function () {
        $this->sql->shouldReceive('columnExists')->with('old_table', 'test_column')->andReturn(true);
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->adapter->shouldReceive('getTitle')->andReturn('MySQL');

        $sqlString = /** @lang text */ 'ALTER TABLE smf_old_table DROP COLUMN test_column';
        $this->sql->shouldReceive('buildSqlString')->andReturn($sqlString);
        $this->adapter->shouldReceive('query')->with($sqlString, Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('dropColumn', ['test_column']);

        expect(true)->toBeTrue();
    });

    it('drops column using dropColumn method for SQLite without calling alterColumn', function () {
        $sqliteAdapter = mock(ExtendedAdapterInterface::class);
        $sqliteAdapter->shouldReceive('getDriver')->andReturn(mock());
        $sqliteAdapter->shouldReceive('getTitle')->andReturn('SQLite');
        $sqliteAdapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $sqliteSql = mock(ExtendedSql::class);
        $sqliteSql->shouldReceive('getAdapter')->andReturn($sqliteAdapter);
        $sqliteSql->shouldReceive('getPrefix')->andReturn('smf_');
        $sqliteSql->shouldNotReceive('columnExists');
        $sqliteSql->shouldNotReceive('buildSqlString');

        $transaction = mock(TransactionInterface::class);
        $transaction->shouldReceive('begin')->once()->andReturn(mock(ConnectionInterface::class));
        $transaction->shouldReceive('commit')->once()->andReturn(mock(ConnectionInterface::class));
        $sqliteSql->shouldReceive('getTransaction')->once()->andReturn($transaction);

        $columnsData = [
            ['name' => 'id', 'type' => 'INTEGER', 'notnull' => 1, 'dflt_value' => null, 'pk' => 1],
            ['name' => 'test_column', 'type' => 'VARCHAR(255)', 'notnull' => 1, 'dflt_value' => null, 'pk' => 0],
        ];

        $sqliteAdapter->shouldReceive('query')
            ->with('PRAGMA table_info("smf_old_table")', Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator($columnsData));

        $sqliteAdapter->shouldReceive('query')
            ->with("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'smf_old_table'", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(null);

        $sqliteAdapter->shouldReceive('query')
            ->with("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'smf_old_table' AND sql IS NOT NULL", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(null);

        $sqliteAdapter->shouldReceive('query')
            ->with(Mockery::on(function ($sql) {
                return str_contains($sql, 'CREATE TABLE')
                    || str_contains($sql, 'INSERT INTO')
                    || str_contains($sql, 'DROP TABLE')
                    || str_contains($sql, 'ALTER TABLE');
            }), Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new class ($sqliteSql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('dropColumn', ['test_column']);

        expect(true)->toBeTrue();
    });

    it('adds prefix index for PostgreSQL', function () {
        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn(mock());
        $adapter->shouldReceive('getTitle')->andReturn('PostgreSQL');
        $adapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $sql = mock(ExtendedSql::class);
        $sql->shouldReceive('getAdapter')->andReturn($adapter);
        $sql->shouldReceive('getPrefix')->andReturn('smf_');

        $adapter->shouldReceive('query')
            ->with('CREATE INDEX IF NOT EXISTS "test_index" ON "smf_old_table" (substring("group" FROM 1 FOR 10))', Adapter::QUERY_MODE_EXECUTE)
            ->once();

        $upgrader = new class ($sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('addPrefixIndex', ['test_index', 'group', 10]);

        expect(true)->toBeTrue();
    });

    it('adds prefix index for SQLite', function () {
        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn(mock());
        $adapter->shouldReceive('getTitle')->andReturn('SQLite');
        $adapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $sql = mock(ExtendedSql::class);
        $sql->shouldReceive('getAdapter')->andReturn($adapter);
        $sql->shouldReceive('getPrefix')->andReturn('smf_');

        $adapter->shouldReceive('query')
            ->with('CREATE INDEX IF NOT EXISTS "test_index" ON "smf_old_table" (substr("group", 1, 10))', Adapter::QUERY_MODE_EXECUTE)
            ->once();

        $upgrader = new class ($sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('addPrefixIndex', ['test_index', 'group', 10]);

        expect(true)->toBeTrue();
    });

    it('creates SQLite indexes with SQL keywords and embedded quotes in identifiers', function () {
        $adapter = new ExtendedAdapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:', 'prefix' => 'smf_']);

        $pdo = $adapter->getDriver()->getConnection()->getResource();
        $pdo->exec('CREATE TABLE "smf_order""items" ("group" INTEGER, "display""name" TEXT)');

        $upgrader = new class (new ExtendedSql($adapter)) extends AbstractTableUpgrader {
            protected string $tableName = 'order"items';

            public function upgrade(): void
            {
                $this->addIndex('by"group', ['group', 'display"name']);
                $this->addPrefixIndex('by"prefix', 'display"name', 3);
            }
        };

        $upgrader->updateTable();
        $upgrader->updateTable();

        $columns     = $pdo->query("SELECT name FROM pragma_index_info('by\"group') ORDER BY seqno");
        $prefixIndex = $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'by\"prefix'");

        expect($columns->fetchAll(PDO::FETCH_COLUMN))->toBe(['group', 'display"name'])
            ->and($prefixIndex->fetchColumn())->toEndWith('ON "smf_order""items" (substr("display""name", 1, 3))');
    });

    it('drops column in sqlite preserving default expression as-is', function () {
        $this->adapter->shouldReceive('getTitle')->andReturn('SQLite');
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->sql->shouldReceive('getAdapter')->andReturn($this->adapter);

        $transaction = mock(TransactionInterface::class);
        $transaction->shouldReceive('begin')->once()->andReturn(mock(ConnectionInterface::class));
        $transaction->shouldReceive('commit')->once()->andReturn(mock(ConnectionInterface::class));
        $this->sql->shouldReceive('getTransaction')->once()->andReturn($transaction);

        $columnsData = [
            ['name' => 'id', 'type' => 'INTEGER', 'notnull' => 1, 'dflt_value' => null, 'pk' => 1],
            ['name' => 'name', 'type' => 'VARCHAR(255)', 'notnull' => 1, 'dflt_value' => "'default_value'", 'pk' => 0],
            ['name' => 'status', 'type' => 'INTEGER', 'notnull' => 0, 'dflt_value' => null, 'pk' => 0],
            ['name' => 'test_column', 'type' => 'TEXT', 'notnull' => 0, 'dflt_value' => null, 'pk' => 0],
        ];

        $this->adapter->shouldReceive('query')
            ->with('PRAGMA table_info("smf_old_table")', Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator($columnsData));

        $this->adapter->shouldReceive('query')
            ->with("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'smf_old_table'", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([]));

        $this->adapter->shouldReceive('query')
            ->with("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'smf_old_table' AND sql IS NOT NULL", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([]));

        $this->adapter->shouldReceive('query')
            ->with(Mockery::on(function ($sql) {
                if (str_contains($sql, 'CREATE TABLE')) {
                    return str_contains($sql, "\"name\" VARCHAR(255) NOT NULL DEFAULT 'default_value'");
                }

                if (str_contains($sql, 'INSERT INTO')) {
                    return str_contains($sql, /** @lang text */ 'SELECT "id", "name", "status" FROM "smf_old_table"');
                }

                if (str_contains($sql, 'DROP TABLE')) {
                    return str_contains($sql, /** @lang text */ 'DROP TABLE "smf_old_table"');
                }

                if (str_contains($sql, 'ALTER TABLE')) {
                    return str_contains($sql, 'RENAME TO "smf_old_table"');
                }

                return false;
            }), Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('dropColumnSqlite', ['test_column']);

        expect(true)->toBeTrue();
    });

    it('returns early in dropColumnSqlite when PRAGMA returns null', function () {
        $this->adapter->shouldReceive('getTitle')->andReturn('SQLite');
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->sql->shouldReceive('getAdapter')->andReturn($this->adapter);
        $this->sql->shouldNotReceive('getTransaction');

        $this->adapter->shouldReceive('query')
            ->with('PRAGMA table_info("smf_old_table")', Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(null);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $upgrader->callMethod('dropColumnSqlite', ['test_column']);

        expect(true)->toBeTrue();
    });

    it('skips index when PRAGMA index_info returns null in getSqlitePreservedIndexes', function () {
        $this->sql->shouldReceive('getAdapter')->andReturn($this->adapter);

        $this->adapter->shouldReceive('query')
            ->with("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'smf_old_table' AND sql IS NOT NULL", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([['name' => 'idx_test', 'sql' => 'CREATE INDEX idx_test ON smf_old_table (col)']]));

        $this->adapter->shouldReceive('query')
            ->with('PRAGMA index_info("idx_test")', Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(null);

        $upgrader = new ReflectionAccessor($this->upgrader);
        $result   = $upgrader->callMethod('getSqlitePreservedIndexes', ['smf_old_table', 'dropped']);

        expect($result)->toBe([]);
    });

    it('rolls back transaction when dropColumnSqlite fails mid-migration', function () {
        $this->adapter->shouldReceive('getTitle')->andReturn('SQLite');
        $this->sql->shouldReceive('getPrefix')->andReturn('smf_');
        $this->sql->shouldReceive('getAdapter')->andReturn($this->adapter);

        $transaction = mock(TransactionInterface::class);
        $transaction->shouldReceive('begin')->once()->andReturn(mock(ConnectionInterface::class));
        $transaction->shouldReceive('rollback')->once()->andReturn(mock(ConnectionInterface::class));
        $this->sql->shouldReceive('getTransaction')->once()->andReturn($transaction);

        $columnsData = [
            ['name' => 'id', 'type' => 'INTEGER', 'notnull' => 1, 'dflt_value' => null, 'pk' => 1],
            ['name' => 'name', 'type' => 'VARCHAR(255)', 'notnull' => 1, 'dflt_value' => null, 'pk' => 0],
        ];

        $this->adapter->shouldReceive('query')
            ->with('PRAGMA table_info("smf_old_table")', Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator($columnsData));

        $this->adapter->shouldReceive('query')
            ->with("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'smf_old_table'", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([]));

        $this->adapter->shouldReceive('query')
            ->with("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'smf_old_table' AND sql IS NOT NULL", Adapter::QUERY_MODE_EXECUTE)
            ->andReturn(new ArrayIterator([]));

        $this->adapter->shouldReceive('query')
            ->with(Mockery::on(fn($sql) => str_contains($sql, 'CREATE TABLE')), Adapter::QUERY_MODE_EXECUTE)
            ->andThrow(new RuntimeException('SQLite failure'));

        $upgrader = new ReflectionAccessor($this->upgrader);

        expect(fn() => $upgrader->callMethod('dropColumnSqlite', ['name']))
            ->toThrow(RuntimeException::class, 'SQLite failure');
    });

    it('creates index if not exists for PostgreSQL', function () {
        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn(mock());
        $adapter->shouldReceive('getTitle')->andReturn('PostgreSQL');
        $adapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $sql = mock(ExtendedSql::class);
        $sql->shouldReceive('getAdapter')->andReturn($adapter);
        $sql->shouldReceive('getPrefix')->andReturn('smf_');

        $adapter->shouldReceive('query')
            ->with(Mockery::on(function ($sql) {
                return str_contains($sql, 'CREATE INDEX IF NOT EXISTS');
            }), Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new class ($sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('createIndexIfNotExists', ['test_index', 'col1, col2']);

        expect(true)->toBeTrue();
    });

    it('creates index if not exists for SQLite', function () {
        $adapter = mock(ExtendedAdapterInterface::class);
        $adapter->shouldReceive('getDriver')->andReturn(mock());
        $adapter->shouldReceive('getTitle')->andReturn('SQLite');
        $adapter->shouldReceive('getPlatform')->andReturn($this->platform);

        $sql = mock(ExtendedSql::class);
        $sql->shouldReceive('getAdapter')->andReturn($adapter);
        $sql->shouldReceive('getPrefix')->andReturn('smf_');

        $adapter->shouldReceive('query')
            ->with(Mockery::on(function ($sql) {
                return str_contains($sql, 'CREATE INDEX IF NOT EXISTS');
            }), Adapter::QUERY_MODE_EXECUTE);

        $upgrader = new class ($sql) extends AbstractTableUpgrader {
            protected string $tableName = 'old_table';

            public function upgrade(): void {}
        };

        $upgraderAccessor = new ReflectionAccessor($upgrader);
        $upgraderAccessor->callMethod('createIndexIfNotExists', ['test_index', 'col1, col2']);

        expect(true)->toBeTrue();
    });

    describe('SQLite integration', function () {
        it('drops column on real SQLite table with prefix, defaults, autoincrement, and indexes', function () {
            $adapter = new ExtendedAdapter([
                'driver'   => 'Pdo_Sqlite',
                'database' => ':memory:',
                'prefix'   => 'smf_',
            ]);

            $adapter->query(/** @lang text */ "
                CREATE TABLE smf_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    title VARCHAR(255) NOT NULL DEFAULT 'untitled',
                    note TEXT,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
            ", Adapter::QUERY_MODE_EXECUTE);

            $adapter->query(/** @lang text */ 'CREATE INDEX idx_items_title ON smf_items (title)', Adapter::QUERY_MODE_EXECUTE);
            $adapter->query(/** @lang text */ 'CREATE INDEX idx_items_note ON smf_items (note)', Adapter::QUERY_MODE_EXECUTE);
            $adapter->query(/** @lang text */ 'CREATE INDEX idx_items_note_expr ON smf_items (substr(note, 1, 10))', Adapter::QUERY_MODE_EXECUTE);
            $adapter->query(/** @lang text */ 'INSERT INTO smf_items (title, note) VALUES (?, ?)', ['First', 'Note 1']);

            $sql      = new ExtendedSql($adapter);
            $upgrader = new class ($sql) extends AbstractTableUpgrader {
                protected string $tableName = 'items';

                public function upgrade(): void
                {
                    $this->dropColumn('note');
                    $this->dropColumn('nonexistent');
                }
            };

            $upgrader->upgrade();

            $columns = [];
            foreach ($adapter->query('PRAGMA table_info("smf_items")', Adapter::QUERY_MODE_EXECUTE) as $row) {
                $columns[$row['name']] = $row;
            }

            expect($columns)->toHaveKeys(['id', 'title', 'created_at'])
                ->and($columns)->not->toHaveKey('note')
                ->and($columns['title']['dflt_value'])->toBe("'untitled'")
                ->and($columns['created_at']['dflt_value'])->toBe('CURRENT_TIMESTAMP');

            $rows = $adapter->query(/** @lang text */ 'SELECT * FROM smf_items', Adapter::QUERY_MODE_EXECUTE)->toArray();
            expect($rows)->toHaveCount(1)
                ->and($rows[0]['title'])->toBe('First');

            $indexes = [];
            foreach ($adapter->query(/** @lang text */ "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'smf_items'", Adapter::QUERY_MODE_EXECUTE) as $row) {
                $indexes[] = $row['name'];
            }

            expect($indexes)->toContain('idx_items_title')
                ->and($indexes)->not->toContain('idx_items_note')
                ->and($indexes)->not->toContain('idx_items_note_expr');

            $tableSql = $adapter->query(/** @lang text */ "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'smf_items'", Adapter::QUERY_MODE_EXECUTE)->current()['sql'];
            expect($tableSql)->toContain('AUTOINCREMENT');
        });

        it('drops column on real SQLite table with composite primary key and skips single-column drop', function () {
            $adapter = new ExtendedAdapter([
                'driver'   => 'Pdo_Sqlite',
                'database' => ':memory:',
                'prefix'   => 'smf_',
            ]);

            $adapter->query(/** @lang text */ '
                CREATE TABLE smf_composite (
                    a INTEGER NOT NULL,
                    b INTEGER NOT NULL,
                    extra TEXT,
                    PRIMARY KEY (b, a)
                )
            ', Adapter::QUERY_MODE_EXECUTE);

            $adapter->query(/** @lang text */ 'INSERT INTO smf_composite (a, b, extra) VALUES (?, ?, ?)', [1, 2, 'val']);

            $sql      = new ExtendedSql($adapter);
            $upgrader = new class ($sql) extends AbstractTableUpgrader {
                protected string $tableName = 'composite';

                public function upgrade(): void
                {
                    $this->dropColumn('extra');
                }
            };

            $upgrader->upgrade();

            $columns = [];
            foreach ($adapter->query('PRAGMA table_info("smf_composite")', Adapter::QUERY_MODE_EXECUTE) as $row) {
                $columns[$row['name']] = $row;
            }

            expect($columns)->toHaveKeys(['a', 'b'])
                ->and($columns)->not->toHaveKey('extra')
                ->and((int) $columns['b']['pk'])->toBe(1)
                ->and((int) $columns['a']['pk'])->toBe(2);

            $adapter->query(/** @lang text */ 'CREATE TABLE smf_single (only_col INTEGER)', Adapter::QUERY_MODE_EXECUTE);

            $singleUpgrader = new class ($sql) extends AbstractTableUpgrader {
                protected string $tableName = 'single';

                public function upgrade(): void
                {
                    $this->dropColumn('only_col');
                }
            };

            $singleUpgrader->upgrade();

            $singleCols = $adapter->query('PRAGMA table_info("smf_single")', Adapter::QUERY_MODE_EXECUTE)->toArray();

            expect($singleCols)->toHaveCount(1);
        });
    });
});
