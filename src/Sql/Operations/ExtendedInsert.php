<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapter;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\Extra\Result\ResultSetWrapper;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Exception\InvalidArgumentException;
use Laminas\Db\Sql\ExpressionInterface;
use Laminas\Db\Sql\Insert;
use Laminas\Db\Sql\SqlInterface;

class ExtendedInsert extends Insert
{
    use TablePrefixTrait;

    /** @var array<array-key, mixed> */
    protected array $batchValues = [];

    /** @var list<string>|null */
    protected ?array $returning = null;

    private bool $isBatchMode = false;

    /** @param list<string>|string|null $returning */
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
        return parent::into($this->applyTablePrefix($table));
    }

    /** @param list<string>|string $columns */
    public function setReturning(array|string $columns): static
    {
        $this->returning = (array) $columns;

        return $this;
    }

    /** @param array<array-key, mixed> $values */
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

    /** @param Adapter|ExtendedAdapterInterface $adapter */
    public function executeInsert(AdapterInterface $adapter): ResultInterface
    {
        if (empty($this->table)) {
            throw new InvalidArgumentException('Table name must be specified for INSERT');
        }

        if ($this->select !== null || $this->hasSqlExpressions($this->getValues())) {
            $statement = $adapter->createStatement();

            $this->prepareStatement($adapter, $statement);

            $returning = $this->getReturning($adapter);
            if ($returning !== '') {
                $statement->setSql($statement->getSql() . $returning);
            }

            return $statement->execute();
        }

        $columns = $this->getColumns();
        $values  = $this->getValues();

        if ($columns === []) {
            throw new InvalidArgumentException('Columns and values must be specified for INSERT');
        }

        $platform     = $adapter->getPlatform();
        $quotedTable  = $this->resolveTable($this->table, $platform);
        $columnList   = $this->buildColumnList($adapter, $columns);
        $placeholders = $this->buildPlaceholders(count($values));

        $sql = sprintf(
            /** @lang text */
            'INSERT INTO %s (%s) VALUES %s%s',
            $quotedTable,
            $columnList,
            $placeholders,
            $this->getReturning($adapter)
        );

        $stmt = $adapter->createStatement($sql, array_values($values));

        return $stmt->execute();
    }

    /** @param Adapter|ExtendedAdapterInterface $adapter */
    public function executeBatch(AdapterInterface $adapter): ResultInterface
    {
        if ($this->batchValues === []) {
            return $this->executeEmptyBatch($adapter);
        }

        [$columns, $placeholders, $allValues] = $this->getBatchQueryData();

        $platform    = $adapter->getPlatform();
        $quotedTable = $this->resolveTable($this->table, $platform);
        $columnList  = $this->buildColumnList($adapter, $columns);

        $sql = sprintf(
            /** @lang text */
            'INSERT INTO %s (%s) VALUES %s%s',
            $quotedTable,
            $columnList,
            implode(',', $placeholders),
            $this->getReturning($adapter)
        );

        return $this->executeBatchQuery($adapter, $sql, $allValues);
    }

    /** @param Adapter|ExtendedAdapterInterface $adapter */
    protected function executeEmptyBatch(AdapterInterface $adapter): ResultInterface
    {
        return $this->executeBatchQuery($adapter, 'SELECT 1 WHERE 0 = 1', []);
    }

    /**
     * @param Adapter|ExtendedAdapterInterface $adapter
     * @param list<mixed> $values
     */
    protected function executeBatchQuery(AdapterInterface $adapter, string $sql, array $values): ResultInterface
    {
        /** @var ResultInterface|ResultSet $result Bound parameters trigger immediate execution. */
        $result = $adapter->query($sql, $values);

        $this->resetBatch();

        return $this->wrapResultIfNeeded($result);
    }

    /** @return array{non-empty-list<array-key>, list<string>, list<mixed>} */
    protected function getBatchQueryData(): array
    {
        $rows     = array_values($this->batchValues);
        $firstRow = $rows[0];

        if (! is_array($firstRow) || $firstRow === []) {
            throw new InvalidArgumentException('Batch rows must be non-empty arrays');
        }

        $columns     = array_keys($firstRow);
        $columnCount = count($columns);
        $allValues   = [];

        foreach ($rows as $row) {
            if (! is_array($row) || count($row) !== $columnCount) {
                throw new InvalidArgumentException('All batch rows must have the same columns');
            }

            foreach ($columns as $column) {
                if (! array_key_exists($column, $row)) {
                    throw new InvalidArgumentException("Missing column '$column' in batch row");
                }

                $allValues[] = $row[$column];
            }
        }

        $placeholders = array_fill(0, count($rows), $this->buildPlaceholders($columnCount));

        return [$columns, $placeholders, $allValues];
    }

    protected function buildPlaceholders(int $count): string
    {
        return '(' . implode(',', array_fill(0, $count, '?')) . ')';
    }

    /** @param list<array-key> $columns */
    protected function buildColumnList(AdapterInterface $adapter, array $columns): string
    {
        $quotedColumns = array_map($adapter->getPlatform()->quoteIdentifier(...), $columns);

        return implode(',', $quotedColumns);
    }

    /** @param array<array-key, mixed> $values */
    protected function hasSqlExpressions(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof ExpressionInterface || $value instanceof SqlInterface) {
                return true;
            }
        }

        return false;
    }

    protected function resetBatch(): void
    {
        $this->batchValues = [];
        $this->isBatchMode = false;
    }

    protected function wrapResultIfNeeded(ResultInterface|ResultSet $result): ResultInterface
    {
        if ($result instanceof ResultSet) {
            return new ResultSetWrapper($result);
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    protected function getValues(): array
    {
        return $this->getRawState()['values'] ?? [];
    }

    /** @return list<array-key> */
    protected function getColumns(): array
    {
        return $this->getRawState()['columns'] ?? [];
    }

    protected function getReturning(AdapterInterface $adapter): string
    {
        if (! $this->returning) {
            return '';
        }

        $platform = $adapter->getPlatform();

        $supported = match ($platform->getName()) {
            'PostgreSQL',
            'SQLite' => true,
            'MySQL'  => $this->isMariaDb($adapter),
            default  => false,
        };

        if (! $supported) {
            return '';
        }

        $quoted = array_map($platform->quoteIdentifier(...), $this->returning);

        return ' RETURNING ' . implode(', ', $quoted);
    }

    protected function isMariaDb(AdapterInterface $adapter): bool
    {
        return $adapter instanceof ExtendedAdapter && stripos($adapter->getVersion(), 'MariaDB') !== false;
    }
}
