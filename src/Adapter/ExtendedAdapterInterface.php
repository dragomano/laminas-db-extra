<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Adapter;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Adapter\Driver\ResultInterface;
use Laminas\Db\Adapter\Driver\StatementInterface;
use Laminas\Db\Adapter\ParameterContainer;
use Laminas\Db\ResultSet\ResultSet;

/**
 * @phpstan-type Parameters array<array-key, mixed>|ParameterContainer
 * @phpstan-type QueryResult ResultInterface|ResultSet|StatementInterface|null
 *
 * @method StatementInterface createStatement(?string $initialSql = null, ?Parameters $initialParameters = null)
 * @method QueryResult query(string $sql, Parameters|string $parametersOrQueryMode = 'prepare')
 */
interface ExtendedAdapterInterface extends AdapterInterface
{
    /** @return array<string, mixed> */
    public function getConfig(): array;

    public function getPrefix(): string;

    public function getVersion(): string;

    public function getTitle(): string;
}
