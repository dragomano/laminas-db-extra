<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Columns;

use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Postgresql;

class AutoIncrementInteger extends UnsignedInteger implements PlatformAwareColumnInterface
{
    use PlatformAwareColumnTrait;

    public function __construct(
        $name = 'id',
        $nullable = false,
        $default = null,
        array $options = [],
        ?PlatformInterface $platform = null
    ) {
        if (! $platform instanceof Postgresql) {
            $options = array_merge(['autoincrement' => true], $options);
        }

        parent::__construct($name, $nullable, $default, $options);

        if ($platform !== null) {
            $this->applyPlatform($platform);
        }
    }

    protected function applyPlatform(PlatformInterface $platform): void
    {
        if ($platform instanceof Postgresql) {
            $this->type = 'SERIAL';

            unset($this->options['autoincrement']);

            return;
        }

        $this->type = 'INTEGER';

        $this->options['autoincrement'] ??= true;
    }
}
