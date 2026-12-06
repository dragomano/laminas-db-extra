<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\TableIdentifier;

class ExtendedSelect extends Select
{
    use TablePrefixTrait;

    /** @param string|TableIdentifier|array<string, string|TableIdentifier>|null $table */
    public function __construct($table = null, private readonly string $prefix = '')
    {
        parent::__construct($table);
    }

    /** @param string|TableIdentifier|array<string, string|TableIdentifier> $table */
    public function from($table): static
    {
        return parent::from($this->prefixTableOrArray($table));
    }

    /**
     * @param string|TableIdentifier|array<string, string|TableIdentifier> $name
     * @param string|array<array-key, string> $columns
     */
    public function join($name, $on, $columns = self::SQL_STAR, $type = self::JOIN_INNER): static
    {
        return parent::join($this->prefixTableOrArray($name), $on, $columns, $type);
    }

    private function prefixTableOrArray(mixed $table): mixed
    {
        if (is_array($table)) {
            foreach ($table as $alias => $tbl) {
                $table[$alias] = $this->applyTablePrefix($tbl);
            }

            return $table;
        }

        return $this->applyTablePrefix($table);
    }
}
