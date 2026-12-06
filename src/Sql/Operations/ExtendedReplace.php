<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Adapter\ParameterContainer;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Sqlite;
use Laminas\Db\Adapter\StatementContainerInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Exception\InvalidArgumentException;
use RuntimeException;

class ExtendedReplace extends ExtendedInsert
{
    /** @var list<string> */
    protected array $conflictKeys = [];

    /**
     * PostgreSQL requires the columns of a unique or primary key.
     *
     * @param list<string> $keys
     */
    public function setConflictKeys(array $keys): static
    {
        $this->conflictKeys = $keys;

        return $this;
    }

    public function getSqlString(?PlatformInterface $adapterPlatform = null): string
    {
        if ($this->isBatch() && $this->batchValues === []) {
            return 'SELECT 1 WHERE 0 = 1';
        }

        $platform = $adapterPlatform ?? new Sqlite();

        $this->validatePlatform($platform);

        if (! $this->isBatch()) {
            $columns = $this->getColumns();
            $sql     = parent::getSqlString($platform);
        } else {
            [$columns, , $values] = $this->getBatchQueryData();

            $quoted = array_map(fn($value) => $this->resolveColumnValue($value, $platform), $values);
            $tuples = array_map(
                static fn(array $row): string => '(' . implode(',', $row) . ')',
                array_chunk($quoted, count($columns))
            );

            $sql = $this->buildValuesStatement($platform, $columns, implode(',', $tuples));
        }

        $returning = in_array($platform->getName(), ['PostgreSQL', 'SQLite'], true) && $this->returning
            ? ' RETURNING ' . implode(', ', array_map($platform->quoteIdentifier(...), $this->returning))
            : '';

        return $this->decorateStatement($platform, $sql, $columns) . $returning;
    }

    public function prepareStatement(
        AdapterInterface $adapter,
        StatementContainerInterface $statementContainer
    ): StatementContainerInterface {
        if ($this->isBatch() && $this->batchValues === []) {
            $statementContainer->setParameterContainer(new ParameterContainer());
            $statementContainer->setSql('SELECT 1 WHERE 0 = 1');

            return $statementContainer;
        }

        $platform = $adapter->getPlatform();

        $this->validatePlatform($platform);

        if (! $this->isBatch()) {
            $columns = $this->getColumns();

            parent::prepareStatement($adapter, $statementContainer);

            $sql = $statementContainer->getSql()
                ?? throw new InvalidArgumentException('Prepared REPLACE statement has no SQL');
        } else {
            [$columns, $placeholders, $values] = $this->getBatchQueryData();

            $statementContainer->setParameterContainer(new ParameterContainer($values));

            $sql = $this->buildValuesStatement($platform, $columns, implode(',', $placeholders));
        }

        $statementContainer->setSql($this->decorateStatement($platform, $sql, $columns) . $this->getReturning($adapter));

        return $statementContainer;
    }

    /** @param Adapter|ExtendedAdapterInterface $adapter */
    public function executeReplace(AdapterInterface $adapter): ResultInterface
    {
        $platform = $adapter->getPlatform();

        $this->validatePlatform($platform);

        if ($this->select !== null || $this->hasSqlExpressions($this->getValues())) {
            $statement = $adapter->createStatement();

            $this->prepareStatement($adapter, $statement);

            return $statement->execute();
        }

        $columns = $this->getColumns();
        $sql     = $this->buildValuesStatement($platform, $columns, $this->buildPlaceholders(count($columns)));
        $sql     = $this->decorateStatement($platform, $sql, $columns) . $this->getReturning($adapter);

        /** @var ResultInterface|ResultSet $result Bound parameters trigger immediate execution. */
        $result = $adapter->query($sql, $this->getValues());

        return $this->wrapResultIfNeeded($result);
    }

    /** @param Adapter|ExtendedAdapterInterface $adapter */
    public function executeBatchReplace(AdapterInterface $adapter): ResultInterface
    {
        if ($this->batchValues === []) {
            return $this->executeEmptyBatch($adapter);
        }

        $platform = $adapter->getPlatform();

        $this->validatePlatform($platform, 'Batch REPLACE');

        [$columns, $placeholders, $values] = $this->getBatchQueryData();

        $sql = $this->buildValuesStatement($platform, $columns, implode(',', $placeholders));
        $sql = $this->decorateStatement($platform, $sql, $columns) . $this->getReturning($adapter);

        return $this->executeBatchQuery($adapter, $sql, $values);
    }

    private function validatePlatform(PlatformInterface $platform, string $operation = 'REPLACE'): void
    {
        $name = $platform->getName();
        if (! in_array($name, ['MySQL', 'PostgreSQL', 'SQLite'], true)) {
            throw new RuntimeException("$operation operation not supported for platform: $name");
        }

        if (empty($this->table)) {
            throw new InvalidArgumentException('Table name must be specified for REPLACE');
        }
    }

    /** @param list<array-key> $columns */
    private function buildValuesStatement(PlatformInterface $platform, array $columns, string $values): string
    {
        if ($columns === []) {
            throw new InvalidArgumentException('Columns and values must be specified for REPLACE');
        }

        $table = $this->resolveTable($this->table, $platform);
        $list  = implode(',', array_map($platform->quoteIdentifier(...), $columns));

        return "INSERT INTO $table ($list) VALUES $values";
    }

    /** @param list<array-key> $columns */
    private function decorateStatement(PlatformInterface $platform, string $sql, array $columns): string
    {
        if ($platform->getName() !== 'PostgreSQL') {
            return 'REPLACE' . substr($sql, strlen('INSERT'));
        }

        if ($this->conflictKeys === []) {
            throw new InvalidArgumentException('Set conflict keys with setConflictKeys() for PostgreSQL UPSERT');
        }

        if ($columns === []) {
            throw new InvalidArgumentException('Specify target columns for PostgreSQL UPSERT from a SELECT');
        }

        $conflict = implode(',', array_map($platform->quoteIdentifier(...), $this->conflictKeys));

        $assignments = array_map(
            static fn($column): string => sprintf('%1$s = EXCLUDED.%1$s', $platform->quoteIdentifier($column)),
            array_diff($columns, $this->conflictKeys)
        );

        $action = $assignments === [] ? 'DO NOTHING' : 'DO UPDATE SET ' . implode(', ', $assignments);

        return "$sql ON CONFLICT ($conflict) $action";
    }
}
