<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Adapter\Driver\ResultInterface;
use RuntimeException;

class ExtendedReplace extends ExtendedInsert
{
    protected array $conflictKeys = [];

    public function setConflictKeys(array $keys): static
    {
        $this->conflictKeys = $keys;

        return $this;
    }

    public function executeReplace(AdapterInterface $adapter): ResultInterface
    {
        $platform = $adapter->getPlatform()->getName();

        return match ($platform) {
            'MySQL', 'SQLite' => $this->executeReplaceInto($adapter),
            'PostgreSQL'      => $this->executeUpsert($adapter),
            default           => throw new RuntimeException("REPLACE operation not supported for platform: $platform"),
        };
    }

    public function executeBatchReplace(AdapterInterface $adapter): ResultInterface
    {
        if (empty($this->batchValues)) {
            return $this->executeEmptyBatch($adapter);
        }

        $platform = $adapter->getPlatform()->getName();

        return match ($platform) {
            'MySQL', 'SQLite' => $this->executeBatchReplaceInto($adapter),
            'PostgreSQL'      => $this->executeBatchUpsert($adapter),
            default           => throw new RuntimeException("Batch REPLACE operation not supported for platform: $platform"),
        };
    }

    protected function getQueryData(): array
    {
        $columns      = $this->getColumns();
        $values       = $this->getValues();
        $placeholders = $this->buildPlaceholders(count($columns));

        return [$columns, $values, $placeholders];
    }

    protected function buildUpdateClause(AdapterInterface $adapter, array $columns): string
    {
        return implode(', ', array_map(
            fn($col): string => sprintf('%1$s = EXCLUDED.%1$s', $adapter->getPlatform()->quoteIdentifier($col)),
            $columns
        ));
    }

    protected function buildConflictClause(AdapterInterface $adapter, array $defaultColumns): string
    {
        $conflictColumns = $this->conflictKeys ?: $defaultColumns;

        return implode(',', array_map([$adapter->getPlatform(), 'quoteIdentifier'], $conflictColumns));
    }

    private function executeReplaceInto(AdapterInterface $adapter): ResultInterface
    {
        [$columns, $values, $placeholders] = $this->getQueryData();

        $columnList = $this->buildColumnList($adapter, $columns);

        $table = $this->resolveTable($this->table, $adapter->getPlatform());

        $sql = sprintf(
            /** @lang text */
            'REPLACE INTO %s (%s) VALUES %s%s',
            $table,
            $columnList,
            $placeholders,
            $this->getReturning($adapter)
        );

        $result = $adapter->query($sql, array_values($values));

        return $this->wrapResultIfNeeded($result);
    }

    private function executeUpsert(AdapterInterface $adapter): ResultInterface
    {
        [$columns, $values, $placeholders] = $this->getQueryData();

        $columnList = $this->buildColumnList($adapter, $columns);

        $updateClause = $this->buildUpdateClause($adapter, $columns);
        $conflictList = $this->buildConflictClause($adapter, [$columns[0]]);

        $table = $this->resolveTable($this->table, $adapter->getPlatform());

        $sql = sprintf(
            /** @lang text */
            'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) DO UPDATE SET %s%s',
            $table,
            $columnList,
            $placeholders,
            $conflictList,
            $updateClause,
            $this->getReturning($adapter)
        );

        $result = $adapter->query($sql, array_values($values));

        return $this->wrapResultIfNeeded($result);
    }

    private function executeBatchReplaceInto(AdapterInterface $adapter): ResultInterface
    {
        [$columns, $placeholders, $allValues] = $this->getBatchQueryData();

        $columnList = $this->buildColumnList($adapter, $columns);

        $table = $this->resolveTable($this->table, $adapter->getPlatform());

        $sql = sprintf(
            /** @lang text */
            'REPLACE INTO %s (%s) VALUES %s%s',
            $table,
            $columnList,
            implode(',', $placeholders),
            $this->getReturning($adapter)
        );

        $queryResult = $adapter->query($sql, $allValues);

        $this->resetBatch();

        return $this->wrapResultIfNeeded($queryResult);
    }

    private function executeBatchUpsert(AdapterInterface $adapter): ResultInterface
    {
        [$columns, $placeholders, $allValues] = $this->getBatchQueryData();

        $columnList = $this->buildColumnList($adapter, $columns);

        $updateClause = $this->buildUpdateClause($adapter, $columns);
        $conflictList = $this->buildConflictClause($adapter, [$columns[0]]);

        $table = $this->resolveTable($this->table, $adapter->getPlatform());

        $sql = sprintf(
            /** @lang text */
            'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) DO UPDATE SET %s%s',
            $table,
            $columnList,
            implode(',', $placeholders),
            $conflictList,
            $updateClause,
            $this->getReturning($adapter)
        );

        $result = $adapter->query($sql, $allValues);

        $this->resetBatch();

        return $this->wrapResultIfNeeded($result);
    }
}
