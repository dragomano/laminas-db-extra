<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Adapter;

use Iterator;
use Laminas\Db\Adapter\Adapter;

class ExtendedAdapter extends Adapter implements ExtendedAdapterInterface
{
    private ?string $version = null;

    /** @param array<string, mixed> $config */
    public function __construct(protected array $config, bool $enableDefaultProfiler = false)
    {
        parent::__construct($this->config);

        if ($enableDefaultProfiler && ! array_key_exists('profiler', $this->config)) {
            $profiler = new ExtendedProfiler($this->getPlatform());

            $this->setProfiler($profiler);

            $this->config['profiler'] = $profiler;
        }
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    public function getPrefix(): string
    {
        return $this->config['prefix'] ?? '';
    }

    public function getVersion(): string
    {
        if ($this->version !== null) {
            return $this->version;
        }

        $query   = $this->getTitle() === 'SQLite' ? 'SELECT sqlite_version() AS version' : 'SELECT VERSION() AS version';
        $result  = $this->query($query, self::QUERY_MODE_EXECUTE);
        $row     = $result instanceof Iterator ? $result->current() : null;
        $version = $row['version'] ?? null;

        if (! is_string($version) || $version === '') {
            return '';
        }

        $this->version = $version;

        return $version;
    }

    public function getTitle(): string
    {
        return $this->getPlatform()->getName();
    }
}
