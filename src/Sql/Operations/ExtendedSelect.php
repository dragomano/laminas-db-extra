<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Sql\Select;

class ExtendedSelect extends Select
{
    use TablePrefixTrait;

    public function __construct($table = null, private readonly string $prefix = '')
    {
        parent::__construct($table);
    }

    public function from($table): static
    {
        return parent::from($this->prefixTableOrArray($table));
    }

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
