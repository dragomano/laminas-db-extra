<?php

declare(strict_types=1);

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Extra\Adapter\AdapterFactory;
use Laminas\Db\Extra\Sql\Columns\AutoIncrementInteger;
use Laminas\Db\Extra\Sql\ExtendedSql;
use Laminas\Db\Extra\Sql\ExtendedTable;
use Laminas\Db\Extra\Sql\Migrations\AbstractTableCreator;
use Laminas\Db\Extra\Sql\Migrations\AbstractTableUpgrader;
use Laminas\Db\Sql\Ddl\Column\Varchar;

describe('SQLite table lifecycle', function () {
    beforeEach(function () {
        $this->sql = new ExtendedSql(AdapterFactory::create([
            'driver'   => 'Pdo_Sqlite',
            'database' => ':memory:',
            'prefix'   => 'app_',
        ]));

        $this->creator = new class ($this->sql) extends AbstractTableCreator {
            protected string $tableName = 'items';

            protected function defineColumns(ExtendedTable $table): void
            {
                $table->addAutoIncrementColumn(new AutoIncrementInteger('item_id'));
                $table->addColumn(new Varchar('name', 64));
                $table->addColumn(new Varchar('legacy', 64, nullable: true));
                $table->addIndex('idx_items_name', ['name']);
                $table->addIndex('idx_items_legacy', ['legacy']);
            }

            protected function getDefaultData(): array
            {
                return [
                    ['name' => 'First'],
                    ['name', 'legacy'],
                    [['First', 'old data'], ['Second', null]],
                ];
            }
        };
    });

    it('creates, seeds, upgrades and drops a prefixed table', function () {
        $upgrader = new class ($this->sql) extends AbstractTableUpgrader {
            protected string $tableName = 'items';

            public function upgrade(): void
            {
                $this->addColumn('status', ['default' => 'active']);
                $this->dropColumn('legacy');
            }
        };

        expect($this->sql->tableExists('items'))->toBeFalse()
            ->and($this->sql->columnExists('items', 'legacy'))->toBeFalse();

        $this->creator->createTable();
        $this->creator->insertDefaultData();
        $this->creator->createTable();
        $this->creator->insertDefaultData();

        expect($this->sql->tableExists('items'))->toBeTrue()
            ->and($this->sql->columnExists('items', 'legacy'))->toBeTrue()
            ->and($this->sql->columnExists('items', 'status'))->toBeFalse();

        $adapter    = $this->sql->getAdapter();
        $indexQuery = 'PRAGMA index_list("app_items")';
        $indexes    = $adapter->query($indexQuery, Adapter::QUERY_MODE_EXECUTE)->toArray();

        expect(array_column($indexes, 'name'))->toContain('idx_items_name', 'idx_items_legacy');

        $upgrader->updateTable();
        $upgrader->updateTable();

        expect($this->sql->tableExists('items'))->toBeTrue()
            ->and($this->sql->columnExists('items', 'legacy'))->toBeFalse()
            ->and($this->sql->columnExists('items', 'status'))->toBeTrue();

        $insert = $this->sql->insert('items', 'item_id')->values(['name' => 'Third']);
        expect($this->sql->execute($insert)->getGeneratedValue('item_id'))->toBe(3);

        $select  = $this->sql->select('items')->order('item_id');
        $rows    = iterator_to_array($this->sql->execute($select), false);
        $indexes = $adapter->query($indexQuery, Adapter::QUERY_MODE_EXECUTE)->toArray();

        expect($rows)->toBe([
            ['item_id' => 1, 'name' => 'First', 'status' => 'active'],
            ['item_id' => 2, 'name' => 'Second', 'status' => 'active'],
            ['item_id' => 3, 'name' => 'Third', 'status' => 'active'],
        ])->and(array_column($indexes, 'name'))->toContain('idx_items_name')
            ->not->toContain('idx_items_legacy');

        $this->creator->dropTable();

        expect($this->sql->tableExists('items'))->toBeFalse()
            ->and($this->sql->columnExists('items', 'status'))->toBeFalse();
    });

    it('returns generated IDs for batch insert and replace and persists the resulting rows', function () {
        $this->creator->createTable();

        $insert = $this->sql->insert('items', 'item_id')->batch([
            ['name' => 'First'],
            ['name' => 'Second'],
        ]);

        $inserted = $this->sql->execute($insert);
        expect($inserted->isQueryResult())->toBeTrue()
            ->and($inserted->getGeneratedValues('item_id'))->toEqualCanonicalizing([1, 2])
            ->and($insert->isBatch())->toBeFalse();

        $replace = $this->sql->replace('items', 'item_id')->batch([
            ['item_id' => 1, 'name' => 'Updated'],
            ['name' => 'Third', 'item_id' => null],
        ]);

        $replaced = $this->sql->execute($replace);
        expect($replaced->isQueryResult())->toBeTrue()
            ->and($replaced->getGeneratedValues('item_id'))->toEqualCanonicalizing([1, 3])
            ->and($replace->isBatch())->toBeFalse();

        $select = $this->sql->select('items')->columns(['item_id', 'name'])->order('item_id');

        expect(iterator_to_array($this->sql->execute($select), false))->toBe([
            ['item_id' => 1, 'name' => 'Updated'],
            ['item_id' => 2, 'name' => 'Second'],
            ['item_id' => 3, 'name' => 'Third'],
        ]);
    });

    it('returns no generated IDs for an empty batch', function (bool $replace) {
        $this->creator->createTable();
        $this->creator->insertDefaultData();

        $batch = ($replace ? $this->sql->replace('items', 'item_id') : $this->sql->insert('items', 'item_id'))
            ->batch([]);

        expect($this->sql->execute($batch)->getGeneratedValues('item_id'))->toBe([])
            ->and($batch->isBatch())->toBeFalse();

        $select = $this->sql->select('items')->columns(['item_id'])->order('item_id');

        expect(array_column(iterator_to_array($this->sql->execute($select), false), 'item_id'))->toBe([1, 2]);
    })->with(['INSERT' => [false], 'REPLACE' => [true]]);
});
