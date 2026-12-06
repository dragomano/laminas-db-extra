<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Result;

use Exception;
use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\ResultSet\ResultSet;
use PDOStatement;

readonly class ExtendedResult implements ExtendedResultInterface
{
    public function __construct(
        private ResultInterface $result,
        private ExtendedAdapterInterface $adapter
    ) {}

    public function getGeneratedValue(string $name = 'id')
    {
        if ($this->result->isQueryResult()) {
            $this->result->rewind();

            $row = $this->result->current();

            if ($row && isset($row[$name])) {
                return $row[$name];
            }
        }

        return $this->result instanceof ResultSetWrapper
            ? $this->result->getGeneratedValue($name)
            : $this->result->getGeneratedValue();
    }

    /** @return list<mixed> */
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

            return $values;
        }

        $singleValue = $this->result->getGeneratedValue();
        if (in_array($singleValue, [null, '', 0, '0'], true)) {
            return [];
        }

        if (! is_numeric($singleValue)) {
            return [$singleValue];
        }

        $queryInfo = $this->extractQueryInfo();
        $count     = $this->result->count();

        if ($queryInfo === null) {
            return [$singleValue];
        }

        $tupleCount    = $queryInfo['tupleCount'];
        $expectedCount = $tupleCount > 0 ? min($count, $tupleCount) : $count;

        if ($expectedCount <= 1) {
            return [$singleValue];
        }

        try {
            $platform    = $this->adapter->getPlatform();
            $quotedName  = $platform->quoteIdentifier($name);
            $quotedTable = $queryInfo['schema'] !== null
                ? $platform->quoteIdentifierChain([$queryInfo['schema'], $queryInfo['table']])
                : $platform->quoteIdentifier($queryInfo['table']);

            $isSqlite = strtolower($this->adapter->getDriver()->getDatabasePlatformName()) === 'sqlite';
            $limit    = $expectedCount;

            if ($isSqlite) {
                /** @var ResultSet $result */
                $result = $this->adapter->query(
                    /** @lang text */
                    "SELECT $quotedName FROM $quotedTable WHERE $quotedName <= ? ORDER BY $quotedName DESC LIMIT $limit",
                    [$singleValue]
                );

                return array_reverse(array_column($result->toArray(), $name));
            }

            /** @var ResultSet $result */
            $result = $this->adapter->query(
                /** @lang text */
                "SELECT $quotedName FROM $quotedTable WHERE $quotedName >= ? ORDER BY $quotedName ASC LIMIT $limit",
                [$singleValue]
            );

            return array_column($result->toArray(), $name);
        } catch (Exception) {
            return [$singleValue];
        }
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

    /** @return ResultSet|null */
    public function buffer()
    {
        if ($this->result instanceof ResultSetWrapper) {
            return $this->result->buffer();
        }

        $this->result->buffer();

        return null;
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

    /**
     * @return array{
     *     schema: ?string,
     *     table: string,
     *     tupleCount: int,
     * }|null
     */
    private function extractQueryInfo(): ?array
    {
        $resource = $this->result->getResource();

        if (! $resource instanceof PDOStatement) {
            return null;
        }

        $queryString = $resource->queryString ?? '';
        $ident       = '(`(?:[^`]|``)+`|"(?:[^"]|"")+"|\[[^\]]+\]|[A-Za-z_][A-Za-z0-9_$-]*)';
        $pattern     = '/^\s*(?:INSERT(?:\s+(?:IGNORE|LOW_PRIORITY|DELAYED|HIGH_PRIORITY|OR\s+\w+))*|REPLACE(?:\s+(?:LOW_PRIORITY|DELAYED))*)\s+(?:INTO\s+)?(?:(?P<schema>' . $ident . ')\s*\.\s*)?(?P<table>' . $ident . ')(?=\s|\(|$)/i';

        if (preg_match($pattern, $queryString, $matches) !== 1) {
            return null;
        }

        return [
            'schema'     => $matches['schema'] !== '' ? $this->unquoteIdentifier($matches['schema']) : null,
            'table'      => $this->unquoteIdentifier($matches['table']),
            'tupleCount' => $this->countValueTuples($queryString),
        ];
    }

    private function unquoteIdentifier(string $identifier): string
    {
        if (str_starts_with($identifier, '`') && str_ends_with($identifier, '`')) {
            return str_replace('``', '`', substr($identifier, 1, -1));
        }

        if (str_starts_with($identifier, '"') && str_ends_with($identifier, '"')) {
            return str_replace('""', '"', substr($identifier, 1, -1));
        }

        if (str_starts_with($identifier, '[') && str_ends_with($identifier, ']')) {
            return substr($identifier, 1, -1);
        }

        return $identifier;
    }

    private function countValueTuples(string $queryString): int
    {
        $length     = strlen($queryString);
        $parenDepth = 0;
        $valuesPos  = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $queryString[$i];

            if (in_array($char, ["'", '"', '`'], true)) {
                $i = $this->skipQuotedSegment($queryString, $i, $length);

                continue;
            }

            if ($char === '(') {
                $parenDepth++;

                continue;
            }

            if ($char === ')' && $parenDepth > 0) {
                $parenDepth--;

                continue;
            }

            if ($parenDepth === 0 && preg_match('/\GVALUES\b/i', $queryString, $match, 0, $i) === 1) {
                $prevIsWord = $i > 0 && preg_match('/[A-Za-z0-9_]/', $queryString[$i - 1]) === 1;
                if (! $prevIsWord) {
                    $valuesPos = $i + strlen($match[0]);

                    break;
                }
            }
        }

        if ($valuesPos === null) {
            return 0;
        }

        $tupleCount = 0;
        $pos        = $valuesPos;

        while ($pos < $length) {
            while ($pos < $length && ctype_space($queryString[$pos])) {
                $pos++;
            }

            if ($pos >= $length || $queryString[$pos] !== '(') {
                break;
            }

            $tupleCount++;

            $depth = 1;

            $pos++;

            while ($pos < $length && $depth > 0) {
                $char = $queryString[$pos];

                if (in_array($char, ["'", '"', '`'], true)) {
                    $pos = $this->skipQuotedSegment($queryString, $pos, $length);
                } elseif ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                }

                $pos++;
            }

            while ($pos < $length && ctype_space($queryString[$pos])) {
                $pos++;
            }

            if ($pos < $length && $queryString[$pos] === ',') {
                $pos++;

                continue;
            }

            break;
        }

        return $tupleCount;
    }

    private function skipQuotedSegment(string $sql, int $pos, int $length): int
    {
        $quote = $sql[$pos];

        $pos++;

        while ($pos < $length) {
            $char = $sql[$pos];

            if ($char === '\\' && $quote !== '`') {
                $pos += 2;

                continue;
            }

            if ($char === $quote) {
                if ($pos + 1 < $length && $sql[$pos + 1] === $quote) {
                    $pos += 2;

                    continue;
                }

                return $pos;
            }

            $pos++;
        }

        return $length - 1;
    }
}
