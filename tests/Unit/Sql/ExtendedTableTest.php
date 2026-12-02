<?php

declare(strict_types=1);

use Laminas\Db\Adapter\Platform\Mysql;
use Laminas\Db\Adapter\Platform\Postgresql;
use Laminas\Db\Adapter\Platform\Sqlite;
use Laminas\Db\Extra\Sql\Columns\AutoIncrementInteger;
use Laminas\Db\Extra\Sql\Columns\MediumInteger;
use Laminas\Db\Extra\Sql\Columns\MediumText;
use Laminas\Db\Extra\Sql\Columns\TinyInteger;
use Laminas\Db\Extra\Sql\ExtendedTable;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Column\Varchar;
use Laminas\Db\Sql\TableIdentifier;

describe('ExtendedTable', function () {
    beforeEach(function () {
        $this->table = new ExtendedTable('test_table');
    });

    it('adds auto increment column and primary key', function () {
        $column = new Integer('id', false, null, ['auto_increment' => true]);
        $result = $this->table->addAutoIncrementColumn($column);

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('adds primary key', function () {
        $column = new Integer('id');

        $this->table->addColumn($column);

        $result = $this->table->addPrimaryKey('id');

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('adds unique column with index name', function () {
        $column = new Varchar('slug', 255);
        $result = $this->table->addUniqueColumn($column, 'unique_slug');

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('adds unique column without index name', function () {
        $column = new Varchar('alias', 100);
        $result = $this->table->addUniqueColumn($column);

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('adds unique key with name', function () {
        $column = new Varchar('title', 255);

        $this->table->addColumn($column);

        $result = $this->table->addUniqueKey('title', 'uk_title');

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('adds unique key without name', function () {
        $column = new Integer('category_id');

        $this->table->addColumn($column);

        $result = $this->table->addUniqueKey('category_id');

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('adds index', function () {
        $result = $this->table->addIndex('idx_name', ['first_name', 'last_name']);

        expect($result)->toBeInstanceOf(ExtendedTable::class);
    });

    it('getSqlString returns index statements for SQLite', function () {
        $this->table->addIndex('idx_email', ['email']);

        $platform = mock(Sqlite::class);
        $platform->shouldReceive('getName')->andReturn('SQLite');
        $platform->shouldReceive('quoteIdentifier')->andReturnUsing(function ($value) {
            return '"' . $value . '"';
        });

        $sql = $this->table->getSqlString($platform);

        $indexStatements = $this->table->getIndexSqlStatements($platform);

        expect($sql)->toContain('CREATE TABLE')
            ->and($indexStatements)->toHaveCount(1)
            ->and($indexStatements[0])->toContain('CREATE INDEX');
    });

    it('getSqlString returns parent SQL for MySQL', function () {
        $this->table->addIndex('idx_email', ['email']);

        $platform = mock(Mysql::class);
        $platform->shouldReceive('getName')->andReturn('MySQL');
        $platform->shouldReceive('quoteIdentifier')->andReturnUsing(function ($value) {
            return '`' . $value . '`';
        });
        $platform->shouldReceive('quoteIdentifierInFragment')->andReturnUsing(function ($value) {
            return '`' . $value . '`';
        });

        $sql = $this->table->getSqlString($platform);

        $indexStatements = $this->table->getIndexSqlStatements($platform);

        expect($sql)->toContain('CREATE TABLE')
            ->and($indexStatements)->toBeEmpty();
    });

    it('getIndexSqlStatements returns empty array for MySQL', function () {
        $this->table->addIndex('idx_email', ['email']);

        $platform = mock(Mysql::class);
        $platform->shouldReceive('getName')->andReturn('MySQL');

        $indexStatements = $this->table->getIndexSqlStatements($platform);

        expect($indexStatements)->toBeEmpty();
    });

    it('separates indexes from constraints for SQLite', function () {
        $this->table->addIndex('idx_email', ['email']);
        $this->table->addPrimaryKey('id');

        $platform = mock(Sqlite::class);
        $platform->shouldReceive('getName')->andReturn('SQLite');
        $platform->shouldReceive('quoteIdentifier')->andReturnUsing(function ($value) {
            return '"' . $value . '"';
        });
        $platform->shouldReceive('quoteIdentifierInFragment')->andReturnUsing(function ($value) {
            return '"' . $value . '"';
        });

        $sql = $this->table->getSqlString($platform);

        expect($sql)->toContain('CREATE TABLE')
            ->and($sql)->not->toContain('idx_email');
    });

    it('getIndexSqlStatements returns all indexes including those added after previous calls', function () {
        $this->table->addIndex('idx_email', ['email']);
        $this->table->addPrimaryKey('id');

        $platform  = new Sqlite();
        $firstCall = $this->table->getIndexSqlStatements($platform);

        $this->table->addIndex('idx_status', ['status']);

        $secondCall = $this->table->getIndexSqlStatements($platform);

        expect($firstCall)->toHaveCount(1)
            ->and($secondCall)->toHaveCount(2)
            ->and($secondCall[0])->toContain('idx_email')
            ->and($secondCall[1])->toContain('idx_status');
    });

    it('getIndexSqlStatements supports TableIdentifier with schema for PostgreSQL', function () {
        $table = new ExtendedTable(new TableIdentifier('users', 'app'));
        $table->addIndex('idx_email', ['email']);

        $statements = $table->getIndexSqlStatements(new Postgresql());

        expect($statements)->toHaveCount(1)
            ->and($statements[0])->toBe('CREATE INDEX "idx_email" ON "app"."users" ("email")');
    });

    it('renders platform-specific column types on the same ExtendedTable without global DbPlatform', function () {
        $table = new ExtendedTable('items');
        $table->addAutoIncrementColumn(new AutoIncrementInteger());
        $table->addColumn(new MediumInteger('author_id', default: null));
        $table->addColumn(new TinyInteger('status', default: null));
        $table->addColumn(new MediumText('body'));
        $table->addColumn(new Varchar('slug', 100));

        $pgSql    = $table->getSqlString(new Postgresql());
        $mysqlSql = $table->getSqlString(new Mysql());

        expect($pgSql)->toContain('"id" SERIAL NOT NULL')
            ->and($pgSql)->toContain('"author_id" INTEGER NOT NULL')
            ->and($pgSql)->toContain('"status" SMALLINT NOT NULL')
            ->and($pgSql)->toContain('"body" TEXT NOT NULL')
            ->and($mysqlSql)->toContain('`author_id` MEDIUMINT NOT NULL')
            ->and($mysqlSql)->toContain('`status` TINYINT NOT NULL')
            ->and($mysqlSql)->toContain('`body` MEDIUMTEXT NOT NULL');
    });
});
