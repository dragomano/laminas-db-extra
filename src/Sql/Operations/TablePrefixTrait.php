<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Operations;

use Laminas\Db\Sql\TableIdentifier;

trait TablePrefixTrait
{
    private function applyTablePrefix(mixed $table): mixed
    {
        if ($this->prefix === '') {
            return $table;
        }

        if (is_string($table)) {
            return $this->prefix . $table;
        }

        if ($table instanceof TableIdentifier) {
            return new TableIdentifier($this->prefix . $table->getTable(), $table->getSchema());
        }

        return $table;
    }
}
