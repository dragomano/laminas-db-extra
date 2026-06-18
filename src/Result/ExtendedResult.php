<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Result;

use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use PDOStatement;
use Throwable;

readonly class ExtendedResult implements ExtendedResultInterface
{
    public function __construct(
        private ResultInterface $result,
        private ExtendedAdapterInterface $adapter
    ) {}

    public function getGeneratedValue(string $name = 'id')
    {
        $driver = strtolower($this->adapter->getDriver()->getDatabasePlatformName());

        if ($driver === 'postgresql') {
            if ($this->result->isQueryResult()) {
                $this->result->rewind();
                $row = $this->result->current();

                if ($row && isset($row[$name])) {
                    return $row[$name];
                }
            }
        }

        return $this->result->getGeneratedValue($name);
    }

    public function getGeneratedValues(string $name = 'id'): array
    {
        $values = [];

        if ($this->result->isQueryResult()) {
            $this->result->rewind();

            while ($this->result->valid()) {
                $row = $this->result->current();
                if ($row && isset($row[$name])) {
                    $values[] = $row[$name];
                }

                $this->result->next();
            }
        } else {
            $singleValue = $this->result->getGeneratedValue($name);
            if ($singleValue !== null) {
                $values[] = $singleValue;
            }

            $tableName = $this->extractTableNameFromQuery();
            $count     = $this->result->count();

            if ($tableName && $count > 1 && $singleValue !== null) {
                try {
                    $platform    = $this->adapter->getPlatform();
                    $quotedName  = $platform->quoteIdentifier($name);
                    $quotedTable = $platform->quoteIdentifier($tableName);

                    $result = $this->adapter->query(
                        /** @lang text */
                        "SELECT $quotedName FROM $quotedTable WHERE $quotedName BETWEEN ? AND ?",
                        [$singleValue, $singleValue + $count - 1]
                    );

                    $values = array_column($result->toArray(), $name);
                } catch (Throwable) {
                }
            }
        }

        return $values;
    }

    public function count(): int
    {
        return $this->result->count();
    }

    public function current(): mixed
    {
        return $this->result->current();
    }

    public function next(): void
    {
        $this->result->next();
    }

    public function key(): mixed
    {
        return $this->result->key();
    }

    public function valid(): bool
    {
        return $this->result->valid();
    }

    public function rewind(): void
    {
        $this->result->rewind();
    }

    public function getAffectedRows(): int
    {
        return $this->result->getAffectedRows();
    }

    public function getResource()
    {
        return $this->result->getResource();
    }

    public function buffer()
    {
        return $this->result->buffer();
    }

    public function isBuffered(): ?bool
    {
        return $this->result->isBuffered();
    }

    public function isQueryResult(): bool
    {
        return $this->result->isQueryResult();
    }

    public function getFieldCount(): int
    {
        return $this->result->getFieldCount();
    }

    private function extractTableNameFromQuery(): ?string
    {
        $resource = $this->result->getResource();

        if ($resource instanceof PDOStatement) {
            $queryString = $resource->queryString ?? '';

            if (preg_match('/(?:INSERT|REPLACE)\s+INTO\s+`?(\w+)`?/i', $queryString, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }
}
