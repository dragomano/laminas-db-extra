<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Migrations;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\StatementInterface;
use Laminas\Db\Extra\Sql\Columns\MediumText;
use Laminas\Db\Extra\Sql\ExtendedSqlInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Ddl\AlterTable;
use Laminas\Db\Sql\Ddl\Column\Column;
use Laminas\Db\Sql\Ddl\Column\ColumnInterface;
use Laminas\Db\Sql\Ddl\Column\Integer;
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

    protected function defineColumn(string $columnName, array $params = []): ColumnInterface
    {
        $type     = $params['type'] ?? 'varchar';
        $size     = $params['size'] ?? 255;
        $nullable = $params['nullable'] ?? false;
        $default  = $params['default'] ?? null;

        $column = match ($type) {
            'mediumtext' => new MediumText(
                $columnName,
                nullable: $nullable,
                default: $default,
                platform: $this->sql->getAdapter()->getPlatform()
            ),
            'varchar'    => new Varchar($columnName, $size, $nullable, $default),
            'int'        => new Integer($columnName, $nullable, $default),
            default      => new Column($columnName, $nullable, $default, options: ['type' => $type]),
        };

        if ($type === 'int' && $size) {
            $column->setOption('length', $size);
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
            );
        }

        $this->query($sqlString);
    }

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
            if ($columnName !== $newName) {
                $this->renameColumn($columnName, $newName);
            }

            if ($params) {
                $alter->changeColumn($newName, $this->defineColumn($newName, $params));
            } else {
                return;
            }
        } elseif ($action === 'drop') {
            $alter->dropColumn($columnName);
        }

        $this->executeSql($alter);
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

    protected function addColumn(string $columnName, array $params = []): void
    {
        $this->alterColumn('add', $columnName, $params);
    }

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

    protected function addIndex(string $indexName, array $columns): void
    {
        $columnList = implode(', ', $columns);

        $this->createIndexIfNotExists($indexName, $columnList);
    }

    protected function addPrefixIndex(string $indexName, string $column, int $length): void
    {
        $platformName = strtolower($this->sql->getAdapter()->getTitle());

        $expr = match ($platformName) {
            'postgresql' => "substring($column FROM 1 FOR $length)",
            'sqlite'     => "substr($column, 1, $length)",
            default      => "$column($length)",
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

        if ($columns === null) {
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

        if ($result === null) {
            return false;
        }

        foreach ($result as $row) {
            if (isset($row['sql']) && preg_match('/\bAUTOINCREMENT\b/i', (string) $row['sql']) === 1) {
                return true;
            }
        }

        return false;
    }

    protected function getSqlitePreservedIndexes(string $tableName, string $droppedColumn): array
    {
        $platform        = $this->sql->getAdapter()->getPlatform();
        $quotedTableName = $platform->quoteValue($tableName);
        $indexes         = $this->query(/** @lang text */ "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = $quotedTableName AND sql IS NOT NULL");

        if ($indexes === null) {
            return [];
        }

        $preserved = [];
        foreach ($indexes as $index) {
            $quotedIndexName = $platform->quoteIdentifier($index['name']);
            $indexColumns    = $this->query("PRAGMA index_info($quotedIndexName)");

            if ($indexColumns === null) {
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

    protected function query(string $sql): ResultSet|StatementInterface|iterable|null
    {
        return $this->sql->getAdapter()->query($sql, Adapter::QUERY_MODE_EXECUTE);
    }

    private function createIndexIfNotExists(string $indexName, string $columnsExpr): void
    {
        $platform        = $this->sql->getAdapter()->getPlatform();
        $fullTableName   = $this->getFullTableName();
        $quotedTable     = $platform->quoteIdentifier($fullTableName);
        $platformName    = strtolower($this->sql->getAdapter()->getTitle());
        $quotedIndexName = $platform->quoteIdentifier($indexName);

        if ($platformName === 'mysql') {
            $quotedIndexNameValue = $platform->quoteValue($indexName);

            $result = $this->query("SHOW INDEX FROM $quotedTable WHERE Key_name = $quotedIndexNameValue");

            if (empty($result->toArray())) {
                $this->query(/** @lang text */ "CREATE INDEX $quotedIndexName ON $quotedTable ($columnsExpr)");
            }
        } else {
            $this->query(/** @lang text */ "CREATE INDEX IF NOT EXISTS $quotedIndexName ON $quotedTable ($columnsExpr)");
        }
    }
}
