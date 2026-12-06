<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\Extra\Result\ExtendedResultInterface;
use Laminas\Db\Extra\Sql\Operations\ExtendedDelete;
use Laminas\Db\Extra\Sql\Operations\ExtendedInsert;
use Laminas\Db\Extra\Sql\Operations\ExtendedReplace;
use Laminas\Db\Extra\Sql\Operations\ExtendedSelect;
use Laminas\Db\Extra\Sql\Operations\ExtendedUpdate;
use Laminas\Db\Sql\PreparableSqlInterface;
use Laminas\Db\Sql\SqlInterface;
use Laminas\Db\Sql\TableIdentifier;

/** @method string buildSqlString(SqlInterface $sqlObject, ?AdapterInterface $adapter = null) */
interface ExtendedSqlInterface
{
    public function getPrefix(): string;

    public function tableExists(string $table): bool;

    public function columnExists(string $table, string $column): bool;

    public function getAdapter(): ExtendedAdapterInterface;

    public function getTransaction(): TransactionInterface;

    /** @param string|TableIdentifier|array<string, string|TableIdentifier>|null $table */
    public function select($table = null): ExtendedSelect;

    /**
     * @param string|TableIdentifier|null $table
     * @param list<string>|string|null $returning
     */
    public function insert($table = null, array|string|null $returning = null): ExtendedInsert;

    /** @param string|TableIdentifier|null $table */
    public function update($table = null): ExtendedUpdate;

    /** @param string|TableIdentifier|null $table */
    public function delete($table = null): ExtendedDelete;

    /**
     * @param string|TableIdentifier|null $table
     * @param list<string>|string|null $returning
     */
    public function replace($table = null, array|string|null $returning = null): ExtendedReplace;

    public function execute(PreparableSqlInterface $sqlObject): ExtendedResultInterface;
}
