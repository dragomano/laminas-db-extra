<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Adapter;

use Laminas\Db\Adapter\Adapter;

class ExtendedAdapter extends Adapter implements ExtendedAdapterInterface
{
    private ?string $version = null;

    public function __construct(protected array $config, bool $enableDefaultProfiler = false)
    {
        parent::__construct($this->config);

        if ($enableDefaultProfiler && ! array_key_exists('profiler', $this->config)) {
            $profiler = new ExtendedProfiler($this->getPlatform());

            $this->setProfiler($profiler);

            $this->config['profiler'] = $profiler;
        }
    }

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
        $row     = $this->query($query, self::QUERY_MODE_EXECUTE)->current();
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
