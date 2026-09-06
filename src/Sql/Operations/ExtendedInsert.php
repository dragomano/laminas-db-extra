<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapter;
use Laminas\Db\Extra\Result\ResultSetWrapper;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Insert;

class ExtendedInsert extends Insert
{
    protected array $batchValues = [];

    protected ?array $returning = null;

    private bool $isBatchMode = false;

    public function __construct(
        $table = null,
        private readonly string $prefix = '',
        array|string|null $returning = null
    ) {
        parent::__construct($table);

        if ($returning !== null) {
            $this->setReturning($returning);
        }
    }

    public function into($table): static
    {
        $table = $this->prefix . $table;

        return parent::into($table);
    }

    public function setReturning(array|string $columns): static
    {
        $this->returning = (array) $columns;

        return $this;
    }

    public function batch(array $values): static
    {
        $this->batchValues = $values;
        $this->isBatchMode = true;

        return $this;
    }

    public function isBatch(): bool
    {
        return $this->isBatchMode;
    }

    public function executeInsert(AdapterInterface $adapter): ResultInterface
    {
        $columns = $this->getColumns();
        $values  = $this->getValues();

        $platform      = $adapter->getPlatform();
        $quotedTable   = $platform->quoteIdentifier($this->table);
        $quotedColumns = array_map($platform->quoteIdentifier(...), $columns);
        $columnList    = implode(',', $quotedColumns);
        $placeholders  = implode(',', array_fill(0, count($values), '?'));

        $sql = sprintf(
            /** @lang text */
            'INSERT INTO %s (%s) VALUES (%s)%s',
            $quotedTable,
            $columnList,
            $placeholders,
            $this->isMariaDb($adapter) ? '' : $this->getReturning($adapter)
        );

        $stmt = $adapter->createStatement($sql, array_values($values));

        return $stmt->execute();
    }

    public function executeBatch(AdapterInterface $adapter): ResultInterface
    {
        if (empty($this->batchValues)) {
            return $adapter->query('SELECT 1 WHERE 0 = 1', []);
        }

        $platform      = $adapter->getPlatform();
        $columns       = array_keys($this->batchValues[0]);
        $quotedTable   = $platform->quoteIdentifier($this->table);
        $quotedColumns = array_map($platform->quoteIdentifier(...), $columns);
        $columnList    = implode(',', $quotedColumns);
        $placeholders  = [];
        $allValues     = [];

        foreach ($this->batchValues as $row) {
            $placeholders[] = '(' . str_repeat('?,', count($columns) - 1) . '?)';
            $allValues      = array_merge($allValues, array_values($row));
        }

        $sql = sprintf(
            /** @lang text */
            'INSERT INTO %s (%s) VALUES %s%s',
            $quotedTable,
            $columnList,
            implode(',', $placeholders),
            $this->getReturning($adapter)
        );

        $queryResult = $adapter->query($sql, $allValues);

        $this->resetBatch();

        return $this->wrapResultIfNeeded($queryResult);
    }

    protected function resetBatch(): void
    {
        $this->batchValues = [];
        $this->isBatchMode = false;
    }

    protected function wrapResultIfNeeded(ResultInterface|ResultSet $result): ResultInterface|ResultSet
    {
        if ($this->returning && $result instanceof ResultSet) {
            return new ResultSetWrapper($result);
        }

        return $result;
    }

    protected function getValues(): array
    {
        return $this->getRawState()['values'] ?? [];
    }

    protected function getColumns(): array
    {
        return $this->getRawState()['columns'] ?? [];
    }

    protected function getReturning(AdapterInterface $adapter): string
    {
        $platformName = $adapter->getPlatform()->getName();

        if (in_array($platformName, ['PostgreSQL', 'SQLite'], true) || $this->isMariaDb($adapter)) {
            if ($this->returning) {
                $quoted = array_map($adapter->getPlatform()->quoteIdentifier(...), $this->returning);

                return ' RETURNING ' . implode(', ', $quoted);
            }
        }

        return '';
    }

    protected function isMariaDb(AdapterInterface $adapter): bool
    {
        return $adapter instanceof ExtendedAdapter && stripos($adapter->getVersion(), 'MariaDB') !== false;
    }
}
