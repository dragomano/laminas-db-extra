<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Columns;

use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Postgresql;
use Laminas\Db\Sql\Ddl\Column\AbstractLengthColumn;

class MediumText extends AbstractLengthColumn implements PlatformAwareColumnInterface
{
    use PlatformAwareColumnTrait;

    protected $type = 'MEDIUMTEXT';

    public function __construct(
        $name,
        $length = null,
        $nullable = false,
        $default = null,
        array $options = [],
        ?PlatformInterface $platform = null
    ) {
        parent::__construct($name, $length, $nullable, $default, $options);

        if ($platform !== null) {
            $this->applyPlatform($platform);
        }
    }

    protected function applyPlatform(PlatformInterface $platform): void
    {
        $this->type = $platform instanceof Postgresql ? 'TEXT' : 'MEDIUMTEXT';
    }
}
