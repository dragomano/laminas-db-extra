<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Columns;

use Laminas\Db\Adapter\Platform\PlatformInterface;

trait PlatformAwareColumnTrait
{
    public function forPlatform(PlatformInterface $platform): static
    {
        $column = clone $this;
        $column->applyPlatform($platform);

        return $column;
    }

    abstract protected function applyPlatform(PlatformInterface $platform): void;
}
