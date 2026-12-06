# Laminas Db Extra

![PHP](https://img.shields.io/badge/PHP-^8.2-blue.svg?style=flat)
[![Coverage Status](https://coveralls.io/repos/github/dragomano/laminas-db-extra/badge.svg?branch=main)](https://coveralls.io/github/dragomano/laminas-db-extra?branch=main)

## Features

- cross-platform UPSERT
- batch operations
- table prefixes

---

## Requirements

- PHP >= 8.2
- PDO with the driver for your database

---

## Installation

```bash
composer require bugo/laminas-db-extra
```

## Usage

Run the examples in order to share one in-memory database. They use SQLite 3.35 or later for `RETURNING`.

### Connect to the database

```php
require 'vendor/autoload.php';

use Laminas\Db\Extra\Adapter\AdapterFactory;
use Laminas\Db\Extra\Sql\ExtendedSql;

$adapter = AdapterFactory::create([
    'driver'   => 'Pdo_Sqlite',
    'database' => ':memory:',
    'prefix'   => 'app_',
]);

$sql = new ExtendedSql($adapter);
```

Use the logical table name `items` in the SQL builder and migrations. The adapter prefix makes the actual name `app_items`.

### Create a table and insert defaults

```php
use Laminas\Db\Extra\Sql\Columns\AutoIncrementInteger;
use Laminas\Db\Extra\Sql\ExtendedTable;
use Laminas\Db\Extra\Sql\Migrations\AbstractTableCreator;
use Laminas\Db\Sql\Ddl\Column\Varchar;

$creator = new class ($sql) extends AbstractTableCreator {
    protected string $tableName = 'items';

    protected function defineColumns(ExtendedTable $table): void
    {
        $table->addAutoIncrementColumn(new AutoIncrementInteger('item_id'));
        $table->addUniqueColumn(new Varchar('sku', 32));
        $table->addColumn(new Varchar('name', 120));
    }

    protected function getDefaultData(): array
    {
        return [
            ['sku' => 'STARTER'],
            ['sku', 'name'],
            ['STARTER', 'Starter item'],
        ];
    }
};

$creator->createTable();
$creator->insertDefaultData();
```

### Insert a batch and read the rows

```php
$insert = $sql->insert('items', returning: 'item_id')->batch([
    ['sku' => 'PENCIL', 'name' => 'Pencil'],
    ['sku' => 'PAPER', 'name' => 'Paper'],
]);

$newIds = $sql->execute($insert)->getGeneratedValues('item_id');

$select = $sql->select('items')->columns(['sku', 'name'])->order('sku ASC');
foreach ($sql->execute($select) as $item) {
    echo $item['sku'] . ': ' . $item['name'] . PHP_EOL;
}
```

### Replace existing rows

```php
$replace = $sql->replace('items')
    ->setConflictKeys(['sku'])
    ->setReturning('item_id')
    ->batch([
        ['sku' => 'PENCIL', 'name' => 'Graphite pencil'],
        ['sku' => 'ERASER', 'name' => 'Eraser'],
    ]);

$replacedIds = $sql->execute($replace)->getGeneratedValues('item_id');
```

On PostgreSQL, `setConflictKeys()` names the columns of a unique constraint for `ON CONFLICT` and `setReturning()` selects the columns to return. SQLite uses `REPLACE`, which can assign a new ID when it replaces a row that has the same SKU.

### Upgrade the schema and run a transaction

```php
use Laminas\Db\Extra\Sql\Migrations\AbstractTableUpgrader;

$upgrader = new class ($sql) extends AbstractTableUpgrader {
    protected string $tableName = 'items';

    public function upgrade(): void
    {
        $this->addColumn('status', ['type' => 'varchar', 'size' => 16, 'default' => 'active']);
    }
};

$upgrader->updateTable();

$sql->getTransaction()->transactional(function () use ($sql): void {
    $update = $sql->update('items')
        ->set(['status' => 'archived'])
        ->where(['sku' => 'STARTER']);

    $sql->execute($update);
});
```

`transactional()` starts a transaction, commits when the callback succeeds and rolls back when it throws.

See more migration and query examples in the [Light Portal repository](https://github.com/dragomano/Light-Portal/tree/master/src/Sources/LightPortal/Database).
