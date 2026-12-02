<?php

declare(strict_types=1);

use Laminas\Db\Extra\Sql\Operations\ExtendedUpdate;
use Laminas\Db\Sql\TableIdentifier;
use Tests\ReflectionAccessor;

describe('ExtendedUpdate', function () {
    it('constructs with prefix', function () {
        $update = new ExtendedUpdate('test', 'prefix_');

        expect($update)->toBeInstanceOf(ExtendedUpdate::class);
    });

    it('constructs without prefix', function () {
        $update        = new ExtendedUpdate('users');
        $reflection    = new ReflectionAccessor($update);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('users');
    });

    it('adds prefix to string table in table', function () {
        $update = new ExtendedUpdate('test', 'prefix_');
        $result = $update->table('users');

        expect($result)->toBeInstanceOf(ExtendedUpdate::class);

        $reflection    = new ReflectionAccessor($update);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('prefix_users');
    });

    it('does not add prefix when prefix is empty in table', function () {
        $update = new ExtendedUpdate('test', '');
        $update->table('users');

        $reflection    = new ReflectionAccessor($update);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('users');
    });

    it('supports set method', function () {
        $update = new ExtendedUpdate('users', 'smf_');
        $result = $update->set(['name' => 'John']);

        expect($result)->toBeInstanceOf(ExtendedUpdate::class);
    });

    it('adds prefix to TableIdentifier in table', function () {
        $update = new ExtendedUpdate(new TableIdentifier('users', 'app'), 'prefix_');
        $table  = $update->getRawState('table');

        expect($table)->toBeInstanceOf(TableIdentifier::class)
            ->and($table->getTableAndSchema())->toBe(['prefix_users', 'app']);
    });
});
