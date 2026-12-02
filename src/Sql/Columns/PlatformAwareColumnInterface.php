<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Columns;

use Laminas\Db\Adapter\Platform\PlatformInterface;

interface PlatformAwareColumnInterface
{
    public function forPlatform(PlatformInterface $platform): static;
}
