<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Columns;

use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Postgresql;

class TinyInteger extends UnsignedInteger implements PlatformAwareColumnInterface
{
    use PlatformAwareColumnTrait;

    protected $type = 'TINYINT';

    public function __construct(
        $name = null,
        $nullable = false,
        $default = 0,
        array $options = [],
        ?PlatformInterface $platform = null
    ) {
        parent::__construct($name, $nullable, $default, $options);

        if ($platform !== null) {
            $this->applyPlatform($platform);
        }
    }

    protected function applyPlatform(PlatformInterface $platform): void
    {
        $this->type = $platform instanceof Postgresql ? 'SMALLINT' : 'TINYINT';
    }
}
