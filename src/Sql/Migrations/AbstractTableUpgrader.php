<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Migrations;

use InvalidArgumentException;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\StatementInterface;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Sqlite;
use Laminas\Db\Extra\Sql\Columns\AutoIncrementInteger;
use Laminas\Db\Extra\Sql\Columns\MediumInteger;
use Laminas\Db\Extra\Sql\Columns\MediumText;
use Laminas\Db\Extra\Sql\Columns\SmallInteger;
use Laminas\Db\Extra\Sql\Columns\TinyInteger;
use Laminas\Db\Extra\Sql\Columns\UnsignedInteger;
use Laminas\Db\Extra\Sql\ExtendedSqlInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Ddl\AlterTable;
use Laminas\Db\Sql\Ddl\Column\Column;
use Laminas\Db\Sql\Ddl\Column\ColumnInterface;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Column\Text;
use Laminas\Db\Sql\Ddl\Column\Varchar;
use Laminas\Db\Sql\SqlInterface;
use Throwable;

abstract class AbstractTableUpgrader implements TableUpgraderInterface
{
    protected string $tableName;

    public function __construct(protected ExtendedSqlInterface $sql) {}

    public function updateTable(): void
    {
        if (! $this->sql->tableExists($this->tableName)) {
            return;
        }

        $this->upgrade();
    }

    /** @param array<string, mixed> $params */
    protected function defineColumn(string $columnName, array $params = []): ColumnInterface
    {
        $type     = strtolower($params['type'] ?? 'varchar');
        $size     = $params['size'] ?? 255;
        $nullable = $params['nullable'] ?? false;
        $default  = $params['default'] ?? null;
        $options  = array_intersect_key($params, ['unsigned' => true]);

        if (($params['auto_increment'] ?? $params['autoincrement'] ?? false) || $type === 'auto_increment') {
            return new AutoIncrementInteger(
                $columnName,
                $nullable,
                $default,
                $options,
                $this->sql->getAdapter()->getPlatform()
            );
        }

        $column = match ($type) {
            'mediumtext' => new MediumText(
                $columnName,
                nullable: $nullable,
                default: $default,
                platform: $this->sql->getAdapter()->getPlatform()
            ),
            'varchar'    => new Varchar($columnName, $size, $nullable, $default),
            'text'       => new Text($columnName, nullable: $nullable, default: $default),
            'tinyint'    => new TinyInteger($columnName, $nullable, $default, $options, $this->sql->getAdapter()->getPlatform()),
            'smallint'   => new SmallInteger($columnName, $nullable, $default, $options),
            'mediumint'  => new MediumInteger($columnName, $nullable, $default, $options, $this->sql->getAdapter()->getPlatform()),
            'int',
            'integer'    => ! empty($options['unsigned'])
                ? new UnsignedInteger($columnName, $nullable, $default, $options)
                : new Integer($columnName, $nullable, $default),
            default      => new Column($columnName, $nullable, $default, options: ['type' => $type]),
        };

        $integerSize = $type === 'int' ? $size : ($params['size'] ?? null);
        if ($column instanceof Integer && $integerSize) {
            $column->setOption('length', $integerSize);
        }

        return $column;
    }

    protected function getFullTableName(?string $name = null): string
    {
        return $this->sql->getPrefix() . ($name ?? $this->tableName);
    }

    protected function executeSql(SqlInterface $builder): void
    {
        $sqlString = $this->sql->buildSqlString($builder);
        $platform  = $this->sql->getAdapter()->getTitle();

        if ($platform === 'PostgreSQL') {
            $sqlString = preg_replace(
                '/\b(INTEGER|SMALLINT|BIGINT|INT)\(\d+\)/i',
                '$1',
                $sqlString
            ) ?? $sqlString;
        }

        $this->query($sqlString);
    }

    /** @param array<string, mixed> $params */
    protected function alterColumn(
        string $action,
        string $columnName,
        array $params = [],
        ?string $newName = null
    ): void {
        $exists = $this->sql->columnExists($this->tableName, $columnName);

        if (($action === 'add' && $exists) || ($action === 'drop' && ! $exists)) {
            return;
        }

        if ($action === 'change' && ! $exists) {
            return;
        }

        $alter = new AlterTable($this->getFullTableName());

        if ($action === 'add') {
            $alter->addColumn($this->defineColumn($columnName, $params));
        } elseif ($action === 'change') {
            $this->changeColumnDefinition($alter, $columnName, $newName ?? $columnName, $params);

            return;
        } elseif ($action === 'drop') {
            $alter->dropColumn($columnName);
        }

        $this->executeSql($alter);
    }

    /** @param array<string, mixed> $params */
    private function changeColumnDefinition(AlterTable $alter, string $oldName, string $newName, array $params): void
    {
        if ($params === []) {
            if ($oldName !== $newName) {
                $this->renameColumn($oldName, $newName);
            }

            return;
        }

        $column = $this->defineColumn($newName, $params);
        switch (strtolower($this->sql->getAdapter()->getTitle())) {
            case 'sqlite':
                (new SqliteColumnChanger($this->sql->getAdapter()))->change($this->getFullTableName(), $oldName, $column);

                return;
            case 'postgresql':
                $this->changePostgresqlColumn($oldName, $column);

                return;
            default:
                $alter->changeColumn($oldName, $column);
                $this->executeSql($alter);
        }
    }

    private function changePostgresqlColumn(string $oldName, ColumnInterface $column): void
    {
        if ($column instanceof AutoIncrementInteger) {
            throw new InvalidArgumentException('Changing a PostgreSQL column to SERIAL requires an explicit sequence migration');
        }

        $platform = $this->sql->getAdapter()->getPlatform();
        $table    = $platform->quoteIdentifier($this->getFullTableName());
        $name     = $platform->quoteIdentifier($oldName);
        $type     = $column->getExpressionData()[0][1][1];
        $type     = preg_replace('/^(INTEGER|SMALLINT|BIGINT|INT)\(\d+\)$/i', '$1', $type);

        $castType = $column instanceof Varchar ? 'TEXT' : $type;
        $nullable = $column->isNullable() ? 'DROP NOT NULL' : 'SET NOT NULL';
        $changes  = [
            "ALTER COLUMN $name DROP DEFAULT",
            "ALTER COLUMN $name TYPE $type USING CAST($name AS $castType)",
            "ALTER COLUMN $name $nullable",
        ];

        $default = $column->getDefault();
        if ($default !== null) {
            $quotedDefault = $platform->quoteValue((string) $default);
            $changes[]     = "ALTER COLUMN $name SET DEFAULT $quotedDefault";
        }

        $sql = "ALTER TABLE $table " . implode(', ', $changes);
        if ($oldName === $column->getName()) {
            $this->query($sql);

            return;
        }

        $transaction = $this->sql->getTransaction();
        $transaction->begin();

        try {
            $this->query($sql);
            $this->renameColumn($oldName, $column->getName());
            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollback();

            throw $e;
        }
    }

    protected function renameColumn(string $oldName, string $newName): void
    {
        $platform      = $this->sql->getAdapter()->getPlatform();
        $fullTableName = $platform->quoteIdentifier($this->getFullTableName());

        $sql = sprintf(
            /** @lang text */
            'ALTER TABLE %s RENAME COLUMN %s TO %s',
            $fullTableName,
            $platform->quoteIdentifier($oldName),
            $platform->quoteIdentifier($newName)
        );

        $this->query($sql);
    }

    /** @param array<string, mixed> $params */
    protected function addColumn(string $columnName, array $params = []): void
    {
        $this->alterColumn('add', $columnName, $params);
    }

    /** @param array<string, mixed> $params */
    protected function changeColumn(string $oldName, string $newName, array $params = []): void
    {
        $this->alterColumn('change', $oldName, $params, $newName);
    }

    protected function dropColumn(string $column): void
    {
        if ($this->isSqlite()) {
            $this->dropColumnSqlite($column);

            return;
        }

        $this->alterColumn('drop', $column);
    }

    /** @param list<string> $columns */
    protected function addIndex(string $indexName, array $columns): void
    {
        $platform   = $this->sql->getAdapter()->getPlatform();
        $columnList = implode(', ', array_map(
            fn(string $column): string => $this->quoteIndexIdentifier($platform, $column),
            $columns
        ));

        $this->createIndexIfNotExists($indexName, $columnList);
    }

    protected function addPrefixIndex(string $indexName, string $column, int $length): void
    {
        $adapter      = $this->sql->getAdapter();
        $platformName = strtolower($adapter->getTitle());
        $quotedColumn = $this->quoteIndexIdentifier($adapter->getPlatform(), $column);

        $expr = match ($platformName) {
            'postgresql' => "substring($quotedColumn FROM 1 FOR $length)",
            'sqlite'     => "substr($quotedColumn, 1, $length)",
            default      => "$quotedColumn($length)",
        };

        $this->createIndexIfNotExists($indexName, $expr);
    }

    protected function renameTable(string $new): void
    {
        $platform = $this->sql->getAdapter()->getPlatform();
        $oldTable = $platform->quoteIdentifier($this->getFullTableName());
        $newTable = $platform->quoteIdentifier($this->getFullTableName($new));

        $this->query(/** @lang text */ "ALTER TABLE $oldTable RENAME TO $newTable");
    }

    protected function isSqlite(): bool
    {
        return strtolower($this->sql->getAdapter()->getTitle()) === 'sqlite';
    }

    protected function dropColumnSqlite(string $columnName): void
    {
        $platform      = $this->sql->getAdapter()->getPlatform();
        $fullTableName = $this->getFullTableName();
        $quotedTable   = $platform->quoteIdentifier($fullTableName);
        $columns       = $this->query("PRAGMA table_info($quotedTable)");

        if (! is_iterable($columns)) {
            return;
        }

        $remainingColumns = [];
        $columnExists     = false;

        foreach ($columns as $column) {
            if ($column['name'] === $columnName) {
                $columnExists = true;

                continue;
            }

            $remainingColumns[] = $column;
        }

        if (! $columnExists || $remainingColumns === []) {
            return;
        }

        $pkColumns = [];
        foreach ($remainingColumns as $column) {
            if (! empty($column['pk'])) {
                $pkColumns[(int) $column['pk']] = $column['name'];
            }
        }

        ksort($pkColumns);

        $hasCompositePk = count($pkColumns) > 1;

        $hasAutoIncrement = ! $hasCompositePk
            && count($pkColumns) === 1
            && $this->hasSqliteAutoIncrement($fullTableName);

        $columnNames = [];
        $columnDefs  = [];

        foreach ($remainingColumns as $column) {
            $quotedColumn  = $platform->quoteIdentifier($column['name']);
            $columnNames[] = $quotedColumn;

            $type = $column['type'] !== '' ? ' ' . $column['type'] : '';
            $def  = $quotedColumn . $type;

            if ($column['notnull']) {
                $def .= ' NOT NULL';
            }

            if ($column['dflt_value'] !== null) {
                $def .= ' DEFAULT ' . $column['dflt_value'];
            }

            if (! $hasCompositePk && ! empty($column['pk'])) {
                $def .= ' PRIMARY KEY';
                if (strcasecmp((string) $column['type'], 'INTEGER') === 0 && $hasAutoIncrement) {
                    $def .= ' AUTOINCREMENT';
                }
            }

            $columnDefs[] = $def;
        }

        if ($hasCompositePk) {
            $quotedPkColumns = array_map($platform->quoteIdentifier(...), $pkColumns);
            $columnDefs[]    = 'PRIMARY KEY (' . implode(', ', $quotedPkColumns) . ')';
        }

        $indexSqls = $this->getSqlitePreservedIndexes($fullTableName, $columnName);

        $tempTable     = $fullTableName . '_temp_' . str_replace('.', '_', uniqid('', true));
        $quotedTemp    = $platform->quoteIdentifier($tempTable);
        $definitions   = implode(', ', $columnDefs);
        $selectColumns = implode(', ', $columnNames);

        $transaction = $this->sql->getTransaction();
        $transaction->begin();

        try {
            $this->query(/** @lang text */ "CREATE TABLE $quotedTemp ($definitions)");
            $this->query(/** @lang text */ "INSERT INTO $quotedTemp ($selectColumns) SELECT $selectColumns FROM $quotedTable");
            $this->query(/** @lang text */ "DROP TABLE $quotedTable");
            $this->query(/** @lang text */ "ALTER TABLE $quotedTemp RENAME TO $quotedTable");

            foreach ($indexSqls as $indexSql) {
                $this->query($indexSql);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollback();

            throw $e;
        }
    }

    protected function hasSqliteAutoIncrement(string $tableName): bool
    {
        $platform        = $this->sql->getAdapter()->getPlatform();
        $quotedTableName = $platform->quoteValue($tableName);
        $result          = $this->query(/** @lang text */ "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = $quotedTableName");

        if (! is_iterable($result)) {
            return false;
        }

        foreach ($result as $row) {
            if (isset($row['sql']) && preg_match('/\bAUTOINCREMENT\b/i', (string) $row['sql']) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    protected function getSqlitePreservedIndexes(string $tableName, string $droppedColumn): array
    {
        $platform        = $this->sql->getAdapter()->getPlatform();
        $quotedTableName = $platform->quoteValue($tableName);
        $indexes         = $this->query(/** @lang text */ "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = $quotedTableName AND sql IS NOT NULL");

        if (! is_iterable($indexes)) {
            return [];
        }

        $preserved = [];
        foreach ($indexes as $index) {
            $quotedIndexName = $platform->quoteIdentifier($index['name']);
            $indexColumns    = $this->query("PRAGMA index_info($quotedIndexName)");

            if (! is_iterable($indexColumns)) {
                continue;
            }

            $usesDroppedColumn = false;
            foreach ($indexColumns as $indexColumn) {
                if (($indexColumn['name'] ?? null) === $droppedColumn) {
                    $usesDroppedColumn = true;

                    break;
                }

                if (($indexColumn['name'] ?? null) === null && ! empty($index['sql'])) {
                    $afterTable = strstr((string) $index['sql'], '(');
                    if ($afterTable !== false && preg_match('/\b' . preg_quote($droppedColumn, '/') . '\b/i', $afterTable) === 1) {
                        $usesDroppedColumn = true;

                        break;
                    }
                }
            }

            if (! $usesDroppedColumn && ! empty($index['sql'])) {
                $preserved[] = $index['sql'];
            }
        }

        return $preserved;
    }

    /** @return ResultSet|StatementInterface|iterable<array-key, mixed>|null */
    protected function query(string $sql): ResultSet|StatementInterface|iterable|null
    {
        return $this->sql->getAdapter()->query($sql, Adapter::QUERY_MODE_EXECUTE);
    }

    private function createIndexIfNotExists(string $indexName, string $columnsExpr): void
    {
        $platform        = $this->sql->getAdapter()->getPlatform();
        $fullTableName   = $this->getFullTableName();
        $quotedTable     = $this->quoteIndexIdentifier($platform, $fullTableName);
        $platformName    = strtolower($this->sql->getAdapter()->getTitle());
        $quotedIndexName = $this->quoteIndexIdentifier($platform, $indexName);

        if ($platformName === 'mysql') {
            $quotedIndexNameValue = $platform->quoteValue($indexName);

            /** @var ResultSet $result */
            $result = $this->query("SHOW INDEX FROM $quotedTable WHERE Key_name = $quotedIndexNameValue");

            if (empty($result->toArray())) {
                $this->query(/** @lang text */ "CREATE INDEX $quotedIndexName ON $quotedTable ($columnsExpr)");
            }
        } else {
            $this->query(/** @lang text */ "CREATE INDEX IF NOT EXISTS $quotedIndexName ON $quotedTable ($columnsExpr)");
        }
    }

    private function quoteIndexIdentifier(PlatformInterface $platform, string $identifier): string
    {
        // SQLite doubles embedded double quotes, which Laminas Db's SQLite platform replaces with apostrophes.
        if ($platform instanceof Sqlite && str_contains($identifier, '"')) {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }

        return $platform->quoteIdentifier($identifier);
    }
}
