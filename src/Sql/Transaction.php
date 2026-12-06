<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql;

use Laminas\Db\Adapter\Driver\ConnectionInterface;
use Laminas\Db\Adapter\Driver\Pdo\Connection as PdoConnection;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

readonly class Transaction implements TransactionInterface
{
    private ConnectionInterface $connection;

    public function __construct(ExtendedAdapterInterface $adapter)
    {
        $this->connection = $adapter->getDriver()->getConnection();
    }

    public function begin(): ConnectionInterface
    {
        return $this->connection->beginTransaction();
    }

    public function rollback(): ConnectionInterface
    {
        return $this->connection->rollback();
    }

    public function commit(): ConnectionInterface
    {
        return $this->connection->commit();
    }

    public function transactional(callable $callback): mixed
    {
        if ($this->isActive()) {
            throw new LogicException('A transaction is already active on this connection');
        }

        $this->begin();

        try {
            $result = $callback();

            $this->commit();

            return $result;
        } catch (Throwable $error) {
            try {
                if ($this->isActive()) {
                    $this->rollback();
                }
            } catch (Throwable $rollbackError) {
                throw new RuntimeException('Transaction rollback failed: ' . $rollbackError->getMessage(), previous: $error);
            }

            throw $error;
        }
    }

    private function isActive(): bool
    {
        if ($this->connection instanceof PdoConnection) {
            /** @var PDO|null $pdo */
            $pdo = $this->connection->isConnected() ? $this->connection->getResource() : null;

            return $pdo?->inTransaction() ?? false;
        }

        if (! is_callable([$this->connection, 'inTransaction']) || ! method_exists($this->connection, 'inTransaction')) {
            throw new LogicException('The connection does not expose its transaction state');
        }

        return (bool) $this->connection->inTransaction();
    }
}
