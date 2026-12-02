<?php

declare(strict_types=1);

use Laminas\Db\Extra\Sql\Operations\ExtendedSelect;
use Laminas\Db\Sql\Exception\InvalidArgumentException as SqlInvalidArgumentException;
use Laminas\Db\Sql\TableIdentifier;
use Tests\ReflectionAccessor;

describe('ExtendedSelect', function () {
    it('constructs with prefix', function () {
        $select = new ExtendedSelect(prefix: 'prefix_');

        expect($select)->toBeInstanceOf(ExtendedSelect::class);
    });

    it('adds prefix to string table in from', function () {
        $select = new ExtendedSelect(null, 'prefix_');
        $result = $select->from('users');

        expect($result)->toBeInstanceOf(ExtendedSelect::class);

        $reflection    = new ReflectionAccessor($select);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('prefix_users');
    });

    it('does not add prefix when prefix is empty', function () {
        $select = new ExtendedSelect(null, '');
        $select->from('users');

        $reflection    = new ReflectionAccessor($select);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe('users');
    });

    it('adds prefix to string table in array from', function () {
        $select = new ExtendedSelect(null, 'prefix_');
        $select->from(['u' => 'users']);

        $reflection    = new ReflectionAccessor($select);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe(['u' => 'prefix_users']);
    });

    it('leaves non-string non-TableIdentifier tables unchanged in array from', function () {
        $select    = new ExtendedSelect(null, 'prefix_');
        $subSelect = new ExtendedSelect('posts', 'prefix_');

        $select->from(['sub' => $subSelect]);

        $reflection    = new ReflectionAccessor($select);
        $tableProperty = $reflection->getProperty('table');

        expect($tableProperty)->toBe(['sub' => $subSelect]);
    });

    it('adds prefix to TableIdentifier in from and join', function () {
        $select = new ExtendedSelect(new TableIdentifier('users', 'app'), 'prefix_');
        $select->join(['p' => new TableIdentifier('posts', 'app')], 'p.user_id = users.id');

        $rawState = $select->getRawState();

        expect($rawState['table'])->toBeInstanceOf(TableIdentifier::class)
            ->and($rawState['table']->getTableAndSchema())->toBe(['prefix_users', 'app'])
            ->and($rawState['joins']->getJoins()[0]['name']['p']->getTableAndSchema())->toBe(['prefix_posts', 'app']);
    });

    it('throws exception when array from contains multiple elements', function () {
        $select = new ExtendedSelect(null, 'prefix_');

        expect(fn() => $select->from(['u' => 'users', 'p' => 'posts']))
            ->toThrow(SqlInvalidArgumentException::class);
    });

    it('throws exception when calling from on read-only select initialized with table', function () {
        $select = new ExtendedSelect('users', 'prefix_');

        expect(fn() => $select->from(['p' => 'posts']))
            ->toThrow(SqlInvalidArgumentException::class);
    });

    it('throws exception for invalid table types', function ($invalidTable) {
        expect(fn() => new ExtendedSelect($invalidTable, 'prefix_'))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        [123],
        [new stdClass()],
        [true],
    ]);

    it('adds prefix to string table in join', function () {
        $select = new ExtendedSelect(null, 'prefix_');
        $result = $select->join('users', 'posts.user_id = users.id');

        expect($result)->toBeInstanceOf(ExtendedSelect::class);
    });

    it('adds prefix to aliased table in join', function () {
        $select = new ExtendedSelect(null, 'prefix_');
        $result = $select->join(['u' => 'users'], 'posts.user_id = u.id');

        expect($result)->toBeInstanceOf(ExtendedSelect::class);
    });

    it('does not add prefix when prefix is empty in join', function () {
        $select = new ExtendedSelect(null, '');
        $result = $select->join('users', 'posts.user_id = users.id');

        expect($result)->toBeInstanceOf(ExtendedSelect::class);
    });
});
