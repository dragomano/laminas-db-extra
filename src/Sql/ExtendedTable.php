<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql;

use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Sql92 as DefaultAdapterPlatform;
use Laminas\Db\Extra\Sql\Columns\PlatformAwareColumnInterface;
use Laminas\Db\Sql\Ddl\Column\ColumnInterface;
use Laminas\Db\Sql\Ddl\Constraint\PrimaryKey;
use Laminas\Db\Sql\Ddl\Constraint\UniqueKey;
use Laminas\Db\Sql\Ddl\CreateTable;
use Laminas\Db\Sql\Ddl\Index\Index;

class ExtendedTable extends CreateTable
{
    public function addAutoIncrementColumn(ColumnInterface $column): static
    {
        $this->addColumn($column);
        $this->addPrimaryKey($column->getName());

        return $this;
    }

    /** @param string|list<string> $column */
    public function addPrimaryKey(string|array $column): static
    {
        $pk = new PrimaryKey($column);

        $this->addConstraint($pk);

        return $this;
    }

    public function addUniqueColumn(ColumnInterface $column, ?string $indexName = null): static
    {
        $this->addColumn($column);
        $this->addUniqueKey($column->getName(), $indexName);

        return $this;
    }

    /** @param string|list<string> $column */
    public function addUniqueKey(string|array $column, ?string $name = null): static
    {
        $uk = new UniqueKey($column);

        if ($name) {
            $uk->setName($name);
        }

        $this->addConstraint($uk);

        return $this;
    }

    /** @param list<string> $columns */
    public function addIndex(string $name, array $columns): static
    {
        $index = new Index($columns, $name);

        $this->addConstraint($index);

        return $this;
    }

    public function getSqlString(?PlatformInterface $adapterPlatform = null): string
    {
        $platform     = $adapterPlatform ?? new DefaultAdapterPlatform();
        $platformName = strtolower($platform->getName());

        $originalColumns = $this->columns;
        $this->columns   = array_map(
            static fn(ColumnInterface $column): ColumnInterface => $column instanceof PlatformAwareColumnInterface
                ? $column->forPlatform($platform)
                : $column,
            $this->columns
        );

        try {
            if (in_array($platformName, ['sqlite', 'postgresql'], true)) {
                $originalConstraints = $this->constraints;

                $this->constraints = array_values(array_filter(
                    $this->constraints,
                    static fn($constraint): bool => ! $constraint instanceof Index
                ));

                try {
                    return parent::getSqlString($adapterPlatform);
                } finally {
                    $this->constraints = $originalConstraints;
                }
            }

            return parent::getSqlString($adapterPlatform);
        } finally {
            $this->columns = $originalColumns;
        }
    }

    /** @return list<string> */
    public function getIndexSqlStatements(?PlatformInterface $adapterPlatform = null): array
    {
        $platform     = $adapterPlatform ?? new DefaultAdapterPlatform();
        $platformName = strtolower($platform->getName());

        if (! in_array($platformName, ['sqlite', 'postgresql'], true)) {
            return [];
        }

        $indexStatements = [];
        $tableName       = $this->resolveTable($this->table, $platform);

        foreach ($this->constraints as $constraint) {
            if (! $constraint instanceof Index) {
                continue;
            }

            $indexName     = $platform->quoteIdentifier($constraint->getName());
            $quotedColumns = array_map($platform->quoteIdentifier(...), $constraint->getColumns());
            $columnList    = implode(', ', $quotedColumns);

            $indexStatements[] = /** @lang text */ "CREATE INDEX $indexName ON $tableName ($columnList)";
        }

        return $indexStatements;
    }
}
