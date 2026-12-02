<?php

declare(strict_types=1);

use Laminas\Db\Extra\Sql\Operations\ExtendedDelete;
use Laminas\Db\Sql\TableIdentifier;
use Laminas\Db\Sql\Where;
use Tests\ReflectionAccessor;

describe('ExtendedDelete', function () {
    it('constructs with prefix', function () {
        $delete = new ExtendedDelete('test', 'prefix_');

        expect($delete)->toBeInstanceOf(ExtendedDelete::class);
    });

    it('constructs without prefix', function () {
        $delete        = new ExtendedDelete('users');
        $reflection    = new ReflectionAccessor($delete);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('users');
    });

    it('adds prefix to string table in from', function () {
        $delete = new ExtendedDelete('test', 'prefix_');
        $result = $delete->from('users');

        expect($result)->toBeInstanceOf(ExtendedDelete::class);

        $reflection    = new ReflectionAccessor($delete);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('prefix_users');
    });

    it('does not add prefix when prefix is empty', function () {
        $delete = new ExtendedDelete('test', '');
        $delete->from('users');

        $reflection    = new ReflectionAccessor($delete);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('users');
    });

    it('supports where method', function () {
        $delete = new ExtendedDelete('users', 'smf_');
        $result = $delete->where->equalTo('id', 1);

        expect($result)->toBeInstanceOf(Where::class);
    });

    it('adds prefix to TableIdentifier in from', function () {
        $delete = new ExtendedDelete(new TableIdentifier('users', 'app'), 'prefix_');
        $table  = $delete->getRawState('table');

        expect($table)->toBeInstanceOf(TableIdentifier::class)
            ->and($table->getTableAndSchema())->toBe(['prefix_users', 'app']);
    });

    it('leaves non-string non-TableIdentifier values unchanged when applying prefix', function () {
        $delete = new ExtendedDelete(null, 'prefix_');
        $delete->from(null);

        expect($delete->getRawState('table'))->toBeNull();
    });
});
