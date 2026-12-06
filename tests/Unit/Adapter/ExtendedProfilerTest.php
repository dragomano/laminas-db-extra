<?php

declare(strict_types=1);

use Laminas\Db\Adapter\ParameterContainer;
use Laminas\Db\Adapter\Platform\Mysql;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Postgresql;
use Laminas\Db\Adapter\Platform\Sqlite;
use Laminas\Db\Adapter\StatementContainerInterface;
use Laminas\Db\Extra\Adapter\AdapterFactory;
use Laminas\Db\Extra\Adapter\ExtendedProfiler;
use Laminas\Db\Sql\Exception\InvalidArgumentException;
use Tests\ReflectionAccessor;

describe('ExtendedProfiler', function () {
    it('constructs with platform', function () {
        $platform = mock(PlatformInterface::class);
        $profiler = new ExtendedProfiler($platform);

        expect($profiler)->toBeInstanceOf(ExtendedProfiler::class);
    });

    it('constructs without platform', function () {
        $profiler = new ExtendedProfiler();

        expect($profiler)->toBeInstanceOf(ExtendedProfiler::class);
    });

    it('starts profiling with string SQL', function () {
        $profiler = new ExtendedProfiler();
        $sql      = /** @lang text */ 'SELECT * FROM users';
        $result   = $profiler->profilerStart($sql);

        expect($result)->toBe($profiler)
            ->and($profiler->getProfiles())->toHaveCount(1);
    });

    it('starts profiling with StatementContainerInterface without platform', function () {
        $profiler       = new ExtendedProfiler();
        $paramContainer = new ParameterContainer([]);

        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn(/** @lang text */ 'SELECT * FROM users');
        $statement->shouldReceive('getParameterContainer')->andReturn($paramContainer);

        $result = $profiler->profilerStart($statement);

        expect($result)->toBe($profiler)
            ->and($profiler->getProfiles())->toHaveCount(1)
            ->and($profiler->getProfiles()[0]['sql'])->toBe(/** @lang text */ 'SELECT * FROM users');
    });

    it('starts profiling with StatementContainerInterface with platform', function () {
        $platform = mock(PlatformInterface::class);
        $platform->shouldReceive('quoteTrustedValue')->andReturn("'1'");

        $profiler       = new ExtendedProfiler($platform);
        $paramContainer = new ParameterContainer(['id' => 1]);

        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn(/** @lang text */ 'SELECT * FROM users WHERE id = :id');
        $statement->shouldReceive('getParameterContainer')->andReturn($paramContainer);

        $result = $profiler->profilerStart($statement);

        expect($result)->toBe($profiler)
            ->and($profiler->getProfiles())->toHaveCount(1);
    });

    it('throws exception for invalid target', function () {
        $profiler = new ExtendedProfiler();

        expect(fn() => $profiler->profilerStart(123))->toThrow(InvalidArgumentException::class);
    });

    it('records empty SQL for a statement that has no SQL yet', function (?PlatformInterface $platform) {
        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn(null);
        $statement->shouldReceive('getParameterContainer')->andReturn(null);

        $profiler = new ExtendedProfiler($platform);
        $profiler->profilerStart($statement);

        expect($profiler->getProfiles()[0]['sql'])->toBe('');
    })->with(['with platform' => [new Sqlite()], 'without platform' => [null]]);

    it('handles null parameter values in statement', function () {
        $platform = mock(PlatformInterface::class);
        $platform->shouldReceive('quoteTrustedValue')->andReturn("'test'");

        $profiler       = new ExtendedProfiler($platform);
        $paramContainer = new ParameterContainer(['id' => 1, 'name' => null]);

        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn(/** @lang text */ 'SELECT * FROM users WHERE id = :id AND name = :name');
        $statement->shouldReceive('getParameterContainer')->andReturn($paramContainer);

        $result = $profiler->profilerStart($statement);

        expect($result)->toBe($profiler)
            ->and($profiler->getProfiles())->toHaveCount(1)
            ->and($profiler->getProfiles()[0]['sql'])->toContain('NULL');
    });

    it('captures backtrace with relevant frame when called from class method', function () {
        $profiler = new ExtendedProfiler();

        $application = new class () {
            public function selectUsers(ExtendedProfiler $profiler): void
            {
                $profiler->profilerStart('SELECT * FROM users');
            }
        };

        $application->selectUsers($profiler);

        expect($profiler->getLastProfile()['backtrace']['function'])->toBe('selectUsers');
    });

    it('returns formatted SQL (simple case)', function () {
        $source /** @lang text */
            = <<<SQL
            SELECT smf_lp_plugins.name AS name, smf_lp_plugins.config AS config, smf_lp_plugins.value AS value FROM smf_lp_plugins
            SQL;

        $formatted /** @lang text */
            = <<<SQL
            SELECT
                smf_lp_plugins.name AS name,
                smf_lp_plugins.config AS config,
                smf_lp_plugins.value AS value
            FROM smf_lp_plugins
            SQL;

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toBe($formatted);
    });

    it('returns formatted SQL (complex case)', function () {
        $source /** @lang text */
            = <<<SQL
            SELECT b.*, COALESCE(NULLIF(t.title, ""), tf.title, "") AS title, COALESCE(NULLIF(t.content, ""), tf.content, "") AS content, pp.name AS name, pp.value AS value FROM smf_lp_blocks AS b LEFT JOIN smf_lp_translations AS t ON t.item_id = b.block_id AND t.type = 'block' AND t.lang = 'russian' LEFT JOIN smf_lp_translations AS tf ON tf.item_id = b.block_id AND tf.type = 'block' AND tf.lang = 'english' LEFT JOIN smf_lp_params AS pp ON pp.item_id = b.block_id AND pp.type = 'block' WHERE status = '1' ORDER BY placement DESC, priority ASC
            SQL;

        $formatted /** @lang text */
            = <<<SQL
            SELECT
                b.*,
                COALESCE(NULLIF(t.title, ""), tf.title, "") AS title,
                COALESCE(NULLIF(t.content, ""), tf.content, "") AS content,
                pp.name AS name,
                pp.value AS value
            FROM smf_lp_blocks AS b
            LEFT JOIN smf_lp_translations AS t ON t.item_id = b.block_id
                AND t.type = 'block'
                AND t.lang = 'russian'
            LEFT JOIN smf_lp_translations AS tf ON tf.item_id = b.block_id
                AND tf.type = 'block'
                AND tf.lang = 'english'
            LEFT JOIN smf_lp_params AS pp ON pp.item_id = b.block_id
                AND pp.type = 'block'
            WHERE status = '1'
            ORDER BY placement DESC, priority ASC
            SQL;

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toBe($formatted);
    });

    it('returns formatted SQL (complex case with subqueries)', function () {
        $source /** @lang text */
            = <<<SQL
            SELECT p.page_id AS page_id, p.slug AS slug, p.permissions AS permissions, pp2.value AS icon, (SELECT smf_lp_translations.title AS title FROM smf_lp_translations WHERE item_id = p.page_id AND type = 'page' AND lang IN ('russian', 'english') ORDER BY lang = 'russian' DESC LIMIT 1) AS page_title FROM smf_lp_pages AS p LEFT JOIN smf_lp_params AS pp ON pp.item_id = p.page_id AND pp.type = 'page' AND pp.name = 'show_in_menu' LEFT JOIN smf_lp_params AS pp2 ON pp2.item_id = p.page_id AND pp2.type = 'page' AND pp2.name = 'page_icon' WHERE p.status = '1' AND p.deleted_at = '0' AND p.created_at <= '1761586699' AND pp.value = '1' AND p.entry_type IN ('default', 'internal') AND EXISTS (SELECT 1 FROM smf_lp_translations WHERE item_id = p.page_id AND type = 'page' AND lang IN ('russian', 'english') AND (title IS NOT NULL AND title != ''))
            SQL;

        $formatted /** @lang text */
            = <<<SQL
            SELECT
                p.page_id AS page_id,
                p.slug AS slug,
                p.permissions AS permissions,
                pp2.value AS icon,
                (
                    SELECT smf_lp_translations.title AS title
                    FROM smf_lp_translations
                    WHERE item_id = p.page_id
                        AND type = 'page'
                        AND lang IN ('russian', 'english')
                    ORDER BY lang = 'russian' DESC
                    LIMIT 1
                ) AS page_title
            FROM smf_lp_pages AS p
            LEFT JOIN smf_lp_params AS pp ON pp.item_id = p.page_id
                AND pp.type = 'page'
                AND pp.name = 'show_in_menu'
            LEFT JOIN smf_lp_params AS pp2 ON pp2.item_id = p.page_id
                AND pp2.type = 'page'
                AND pp2.name = 'page_icon'
            WHERE p.status = '1'
                AND p.deleted_at = '0'
                AND p.created_at <= '1761586699'
                AND pp.value = '1'
                AND p.entry_type IN ('default', 'internal')
                AND EXISTS (
                    SELECT 1
                    FROM smf_lp_translations
                    WHERE item_id = p.page_id
                        AND type = 'page'
                        AND lang IN ('russian', 'english')
                        AND (title IS NOT NULL AND title != '')
                )
            SQL;

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toBe($formatted);
    });

    it('handles SQL with LIMIT and OFFSET without quotes', function () {
        $source /** @lang text */
            = 'SELECT * FROM users LIMIT 10 OFFSET 20';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('LIMIT 10')
            ->and($result)->toContain('OFFSET 20');
    });

    it('handles SQL with LIMIT and OFFSET with quotes', function () {
        $source /** @lang text */
            = "SELECT * FROM users LIMIT '10' OFFSET '20'";

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain("LIMIT '10'")
            ->and($result)->toContain("OFFSET '20'");
    });

    it('handles SQL with unclosed subquery parenthesis', function () {
        $source /** @lang text */
            = 'SELECT * FROM users WHERE id IN (SELECT id FROM posts';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('SELECT');
    });

    it('ignores profiler-related frames', function () {
        $profiler = new ExtendedProfiler();
        $accessor = new ReflectionAccessor($profiler);

        $frame = ['file' => '/app/MyProfiler.php', 'function' => 'test', 'class' => 'Test'];
        expect($accessor->callMethod('isFrameIgnored', [$frame]))->toBeTrue();
    });

    it('ignores system paths', function () {
        $profiler = new ExtendedProfiler();
        $accessor = new ReflectionAccessor($profiler);

        $frame = ['file' => '/usr/share/php/test.php', 'function' => 'test', 'class' => 'Test'];
        expect($accessor->callMethod('isFrameIgnored', [$frame]))->toBeTrue();
    });

    it('ignores phar paths', function () {
        $profiler = new ExtendedProfiler();
        $accessor = new ReflectionAccessor($profiler);

        $frame = ['file' => 'phar://vendor/test.php', 'function' => 'test', 'class' => 'Test'];
        expect($accessor->callMethod('isFrameIgnored', [$frame]))->toBeTrue();
    });

    it('does not ignore relevant frames', function () {
        $profiler = new ExtendedProfiler();
        $accessor = new ReflectionAccessor($profiler);

        $frame = ['file' => '/app/MyClass.php', 'function' => 'myMethod', 'class' => 'MyClass'];
        expect($accessor->callMethod('isFrameIgnored', [$frame]))->toBeFalse();
    });

    it('considers frame relevant when it has file and class', function () {
        $profiler = new ExtendedProfiler();
        $accessor = new ReflectionAccessor($profiler);

        $frame = ['file' => '/app/Test.php', 'class' => 'TestClass'];
        expect($accessor->callMethod('isFrameRelevant', [$frame]))->toBeTrue();
    });

    it('considers frame irrelevant when it has no class', function () {
        $profiler = new ExtendedProfiler();
        $accessor = new ReflectionAccessor($profiler);

        $frame = ['file' => '/app/functions.php', 'function' => 'myFunction'];
        expect($accessor->callMethod('isFrameRelevant', [$frame]))->toBeFalse();
    });

    it('returns null backtrace when all frames are irrelevant', function () {
        $profiler = new class () extends ExtendedProfiler {
            protected function isFrameRelevant(array $frame): bool
            {
                return false;
            }
        };

        $accessor  = new ReflectionAccessor($profiler);
        $backtrace = $accessor->callMethod('captureBacktrace');

        expect($backtrace)->toBeNull();
    });

    it('formats short SELECT without line breaks', function () {
        $source /** @lang text */
            = 'SELECT id, name FROM users';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('SELECT id, name');
    });

    it('formats SELECT with single column', function () {
        $source /** @lang text */
            = 'SELECT id FROM users';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('SELECT id');
    });

    it('formats SQL with GROUP BY keyword', function () {
        $source /** @lang text */
            = 'SELECT id, name FROM users GROUP BY name';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('GROUP BY name');
    });

    it('formats SQL with HAVING keyword', function () {
        $source /** @lang text */
            = 'SELECT id, COUNT(*) as count FROM users GROUP BY id HAVING count > 1';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('HAVING count > 1');
    });

    it('formats SQL with RIGHT JOIN keyword', function () {
        $source /** @lang text */
            = 'SELECT u.id, p.name FROM users u RIGHT JOIN posts p ON u.id = p.user_id';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('RIGHT JOIN posts p');
    });

    it('formats SQL with INNER JOIN keyword', function () {
        $source /** @lang text */
            = 'SELECT u.id, p.name FROM users u INNER JOIN posts p ON u.id = p.user_id';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('INNER JOIN posts p');
    });

    it('formats SQL with OUTER JOIN keyword', function () {
        $source /** @lang text */
            = 'SELECT u.id, p.name FROM users u LEFT OUTER JOIN posts p ON u.id = p.user_id';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('OUTER JOIN posts p');
    });

    it('formats SQL with CROSS JOIN keyword', function () {
        $source /** @lang text */
            = 'SELECT u.id, p.name FROM users u CROSS JOIN posts p';

        $accessor = new ReflectionAccessor(new ExtendedProfiler());
        $result   = $accessor->callMethod('formatSql', [$source]);

        expect($result)->toContain('CROSS JOIN posts p');
    });

    it('renders actual SQLite positional parameters without changing literal text', function () {
        $adapter = AdapterFactory::create(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $value   = 'WHERE  AND :other ?' . PHP_EOL . "O'Reilly " . chr(96) . 'tag' . chr(96) . '\\';
        $result = $adapter->query("SELECT ? AS value, '?' AS question, ? AS empty, ? AS final", [$value, null, 3]);

        expect((array) $result->current())->toBe(['value' => $value, 'question' => '?', 'empty' => null, 'final' => 3])
            ->and($adapter->getProfiler()->getLastProfile()['sql'])
            ->toBe("SELECT '" . str_replace("'", "''", $value) . "' AS value, '?' AS question, NULL AS empty, '3' AS final");
    });

    it('substitutes whole named parameters only in SQL code and supports colon-prefixed keys', function () {
        $profiler = new ExtendedProfiler(new Mysql());

        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn(<<<'SQL'
        SELECT :long_name, :id, :id_suffix, ':id', `:id FROM  JOIN`
        FROM users /* WHERE :id ? */
        WHERE id = :id -- AND :id ?
        AND owner = :long_name
        SQL);

        $statement->shouldReceive('getParameterContainer')->andReturn(new ParameterContainer([
            'long_name' => ':id FROM  AND `quoted`',
            ':id' => 42,
        ]));

        $profile = $profiler->profilerStart($statement)->getLastProfile();
        expect($profile['sql'])
            ->toContain("':id FROM  AND `quoted`'")
            ->and($profile['sql'])->toContain("'42'")
            ->and($profile['sql'])->toContain(':id_suffix')
            ->and($profile['sql'])->toContain("':id'")
            ->and($profile['sql'])->toContain('`:id FROM  JOIN`')
            ->and($profile['sql'])->toContain('/* WHERE :id ? */')
            ->and($profile['sql'])->toContain("-- AND :id ?\n")
            ->and($profile['sql'])->toContain("owner = ':id FROM  AND `quoted`'");

        $statement->getParameterContainer()->offsetSet('long_name', 'new value');
        expect($profile['parameters']->getNamedArray()['long_name'])->toBe(':id FROM  AND `quoted`');
    });

    it('preserves PostgreSQL casts, dollar-quoted strings, question mark operators and nested comments', function () {
        $profiler = new ExtendedProfiler(new Postgresql());

        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn(<<<'SQL'
        SELECT ?::text, doc ?? ?, doc ?| array['id'], doc ?& array['key'], doc @? '$.items',
               $tag$ :id ? (SELECT 1 FROM  example) $tag$
        FROM items /* outer /* :id */ WHERE ? */
        WHERE id = ?
        SQL);

        $statement->shouldReceive('getParameterContainer')->andReturn(new ParameterContainer(['before', 'key', null]));

        $sql = $profiler->profilerStart($statement)->getLastProfile()['sql'];

        expect($sql)->toContain("E'before'::text")
            ->and($sql)->toContain("doc ?? E'key'")
            ->and($sql)->toContain("doc ?| array['id']")
            ->and($sql)->toContain("doc ?& array['key']")
            ->and($sql)->toContain('doc @? ')
            ->and($sql)->toContain('$tag$ :id ? (SELECT 1 FROM  example) $tag$')
            ->and($sql)->toContain('/* outer /* :id */ WHERE ? */')
            ->and($sql)->toEndWith('WHERE id = NULL');
    });

    it('preserves named parameters in bracket-quoted identifiers and handles an absent container', function () {
        $profiler = new ExtendedProfiler(new Sqlite(new PDO('sqlite::memory:')));

        $statement = mock(StatementContainerInterface::class);
        $statement->shouldReceive('getSql')->andReturn('SELECT :value AS [from  :value]');
        $statement->shouldReceive('getParameterContainer')->andReturn(null, null, new ParameterContainer(['value' => 9]));

        $profile = $profiler->profilerStart($statement)->getLastProfile();

        expect($profile['sql'])->toBe('SELECT :value AS [from  :value]')
            ->and($profile['parameters'])->toBeNull();

        expect($profiler->profilerStart($statement)->getLastProfile()['sql'])->toBe("SELECT '9' AS [from  :value]");
    });

    it('formats lowercase nested selects and keeps literal and function syntax intact', function () {
        $source = <<<'SQL'
        select substring(label FROM 1 FOR 2), 'a''b, (select FROM  WHERE)' AS literal, "Mixed  WHERE" AS quoted
        from records where id in(select id from records where name='a\\' and value='odd\' AND  OR,()')
        SQL;
        $accessor = new ReflectionAccessor(new ExtendedProfiler(new Mysql()));
        $formatted = $accessor->callMethod('formatSql', [$source]);

        expect($formatted)->toContain('substring(label FROM 1 FOR 2)')
            ->and($formatted)->toContain("'a''b, (select FROM  WHERE)'")
            ->and($formatted)->toContain('"Mixed  WHERE"')
            ->and($formatted)->toContain("IN (\n        select id\n        FROM records\n        WHERE")
            ->and($formatted)->toContain(<<<'SQL'
            name='a\\'
                        AND value='odd\' AND  OR,()'
            SQL);
    });

    it('preserves PostgreSQL escape strings and newlines between adjacent literals', function () {
        $profiler = new ReflectionAccessor(new ExtendedProfiler(new Postgresql()));

        $source = <<<'SQL'
        SELECT E'a\' FROM  WHERE', 'first'
          'second' FROM items
        SQL;
        expect($profiler->callMethod('formatSql', [$source]))
            ->toBe(<<<'SQL'
            SELECT E'a\' FROM  WHERE', 'first'
              'second'
            FROM items
            SQL);
    });

    it('formats the FROM clause of an UPDATE without reflowing assignments like SELECT columns', function () {
        $profiler = new ReflectionAccessor(new ExtendedProfiler(new Postgresql()));

        $source = "UPDATE items SET label = 'a  FROM  b', note = 'c', active = true FROM src WHERE items.id = src.id";

        expect($profiler->callMethod('formatSql', [$source]))->toBe(<<<'SQL'
        UPDATE items SET label = 'a  FROM  b', note = 'c', active = true
        FROM src
        WHERE items.id = src.id
        SQL);
    });

    it('distinguishes upstream and system paths from this package on Windows', function () {
        $profiler = new ReflectionAccessor(new ExtendedProfiler());

        $ignored = static fn(string $path, string $class): bool => $profiler->callMethod('isFrameIgnored', [[
            'file' => $path,
            'function' => 'execute',
            'class' => $class,
        ]]);

        expect($ignored('C:\Windows\php\run.php', 'SystemRunner'))->toBeTrue()
            ->and($ignored('C:\work\vendor\laminas\laminas-db\src\Adapter\Adapter.php', 'Laminas\Db\Adapter\Adapter'))->toBeTrue()
            ->and($ignored('C:\work\src\Database.php', 'Laminas\Db\Adapter\Adapter'))->toBeTrue()
            ->and($ignored('C:\work\vendor\bugo\laminas-db-extra\src\Sql\ExtendedSql.php', 'Laminas\Db\Extra\Sql\ExtendedSql'))->toBeFalse()
            ->and($ignored('C:\work\src\LaminasBridge.php', 'App\LaminasBridge'))->toBeFalse();
    });
});
