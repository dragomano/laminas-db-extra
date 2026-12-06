<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Sql\Migrations;

use Laminas\Db\Extra\Adapter\ExtendedAdapterInterface;
use Laminas\Db\Extra\Sql\Columns\AutoIncrementInteger;
use Laminas\Db\Sql\Ddl\Column\ColumnInterface;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class SqliteColumnChanger
{
    private PDO $connection;

    public function __construct(ExtendedAdapterInterface $adapter)
    {
        $this->connection = $adapter->getDriver()->getConnection()->getResource();
    }

    public function change(string $table, string $oldName, ColumnInterface $column): void
    {
        $pdo = $this->connection;
        if ($pdo->inTransaction()) {
            throw new RuntimeException('SQLite column changes must start outside an existing transaction');
        }

        $foreignKeys = (bool) $this->query('PRAGMA foreign_keys')->fetchColumn();
        $legacyAlter = (bool) $this->query('PRAGMA legacy_alter_table')->fetchColumn();

        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('PRAGMA legacy_alter_table = OFF');

        try {
            $pdo->beginTransaction();

            if ($oldName !== $column->getName()) {
                $this->renameColumn($table, $oldName, $column->getName());
            }

            $this->rebuild($table, $column);

            if ($foreignKeys && $this->query('PRAGMA foreign_key_check')->fetch() !== false) {
                throw new RuntimeException('SQLite column change would violate foreign key constraints');
            }

            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $error;
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ' . (int) $foreignKeys);
            $pdo->exec('PRAGMA legacy_alter_table = ' . (int) $legacyAlter);
        }
    }

    private function renameColumn(string $table, string $oldName, string $newName): void
    {
        $table = $this->quoteIdentifier($table);
        $old   = $this->quoteIdentifier($oldName);
        $new   = $this->quoteIdentifier($newName);

        $this->connection->exec("ALTER TABLE $table RENAME COLUMN $old TO $new");
    }

    private function rebuild(string $table, ColumnInterface $column): void
    {
        $pdo     = $this->connection;
        $literal = $pdo->quote($table);

        $schema = $this->query(
            "SELECT type, sql FROM sqlite_schema WHERE tbl_name = $literal AND sql IS NOT NULL ORDER BY type"
        )->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);

        $definition  = $schema['table'][0] ?? '';
        $replacement = $this->replaceDefinition($definition, $column);
        $tempName    = $table . '_temp_' . bin2hex(random_bytes(8));
        $temp        = $this->quoteIdentifier($tempName);
        $name        = $this->quoteIdentifier($table);

        $tableColumns    = $this->query("SELECT name, hidden FROM pragma_table_xinfo($literal)")->fetchAll(PDO::FETCH_ASSOC);
        $writableColumns = array_filter($tableColumns, static fn(array $column): bool => (int) $column['hidden'] === 0);
        $names           = array_column($writableColumns, 'name');

        $rowIdAliases = array_diff(
            ['_rowid_', 'rowid', 'oid'],
            array_map(strtolower(...), array_column($tableColumns, 'name'))
        );

        if ($rowIdAliases !== [] && ! preg_match('/\bWITHOUT\s+ROWID\s*(?:,\s*STRICT)?\s*$/i', $definition)) {
            array_unshift($names, reset($rowIdAliases));
        }

        $columns = implode(', ', array_map($this->quoteIdentifier(...), $names));

        $sequence = $this->query("SELECT 1 FROM sqlite_schema WHERE name = 'sqlite_sequence'")->fetchColumn()
            ? $this->query("SELECT seq FROM sqlite_sequence WHERE name = $literal")->fetchColumn()
            : false;

        $pdo->exec('CREATE TABLE ' . $temp . $replacement);
        $pdo->exec("INSERT INTO $temp ($columns) SELECT $columns FROM $name");
        $pdo->exec("DROP TABLE $name");

        // Views can refer to the original name while it is temporarily absent.
        $pdo->exec('PRAGMA legacy_alter_table = ON');
        $pdo->exec("ALTER TABLE $temp RENAME TO $name");

        foreach (array_merge($schema['index'] ?? [], $schema['trigger'] ?? []) as $sql) {
            $pdo->exec($sql);
        }

        if ($sequence !== false) {
            $seq = (int) $sequence;
            $pdo->exec("UPDATE sqlite_sequence SET seq = MAX(seq, $seq) WHERE name = $literal");
            $pdo->exec("INSERT INTO sqlite_sequence (name, seq) SELECT $literal, $seq WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = $literal)");
        }
    }

    private function query(string $sql): PDOStatement
    {
        $statement = $this->connection->query($sql);
        if ($statement === false) {
            throw new RuntimeException('SQLite query failed: ' . ($this->connection->errorInfo()[2] ?? 'unknown error'));
        }

        return $statement;
    }

    private function replaceDefinition(string $schema, ColumnInterface $column): string
    {
        // sqlite_schema stores ordinary tables as CREATE TABLE followed by the name and definition.
        $tableTokens = $this->tokens($schema);

        [$body, $offset] = $tableTokens[3] ?? ['', 0];

        if (! str_starts_with($body, '(')) {
            throw new RuntimeException('SQLite column changes require an ordinary table');
        }

        $definitions  = substr($body, 1, -1);
        $start        = 0;
        $delimiters   = array_filter($this->tokens($definitions), static fn(array $token): bool => $token[0] === ',');
        $delimiters[] = ['', strlen($definitions)];

        foreach ($delimiters as [, $end]) {
            $definition = substr($definitions, $start, $end - $start);
            $tokens     = $this->tokens($definition);

            if ($tokens !== [] && strcasecmp($this->unquoteIdentifier($tokens[0][0]), $column->getName()) === 0) {
                $replacement = $this->replaceColumn($column, $definition, $tokens);
                $body        = substr_replace($body, $replacement, $start + 1, $end - $start);

                return $body . substr($schema, $offset + strlen($tableTokens[3][0]));
            }

            $start = $end + 1;
        }

        throw new RuntimeException('SQLite column definition was not found');
    }

    /** @param non-empty-list<array{string, int}> $tokens */
    private function replaceColumn(ColumnInterface $column, string $definition, array $tokens): string
    {
        if ($column instanceof AutoIncrementInteger && ! in_array('AUTOINCREMENT', array_map(strtoupper(...), array_column($tokens, 0)), true)) {
            throw new RuntimeException('Adding SQLite AUTOINCREMENT requires an explicit primary key migration');
        }

        $constraints = ['CONSTRAINT', 'PRIMARY', 'NOT', 'NULL', 'UNIQUE', 'CHECK', 'DEFAULT', 'COLLATE', 'REFERENCES', 'GENERATED', 'AS'];

        $first = 1;
        $count = count($tokens);

        while ($first < $count && ! in_array(strtoupper($tokens[$first][0]), $constraints, true)) {
            $first++;
        }

        $offset = $tokens[$first][1] ?? strlen($definition);
        $kept   = '';

        for ($i = $first; $i < $count; $i++) {
            $keyword = strtoupper($tokens[$i][0]);
            $begin   = $tokens[$i][1];

            if ($keyword === 'CONSTRAINT') {
                $i += 2;

                $keyword = strtoupper($tokens[$i][0]);
            }

            $notNull = $keyword === 'NOT' && strtoupper($tokens[$i + 1][0]) === 'NULL';

            if ($notNull) {
                $i++;

                if (strtoupper($tokens[$i + 1][0] ?? '') === 'ON') {
                    $i += 3;
                }
            } elseif ($keyword === 'DEFAULT' && strtoupper($tokens[$i - 1][0]) !== 'SET') {
                $i += in_array($tokens[$i + 1][0], ['+', '-'], true) ? 2 : 1;
            } else {
                continue;
            }

            $kept  .= substr($definition, $offset, $begin - $offset);
            $offset = $tokens[$i + 1][1] ?? strlen($definition);
        }

        $type = $column->getExpressionData()[0][1][1];
        $type = preg_replace('/^INTEGER\(\d+\)$/i', 'INTEGER', $type);

        $nullability    = $column->isNullable() ? '' : ' NOT NULL';
        $default        = $column->getDefault();
        $defaultSql     = $default === null ? '' : ' DEFAULT ' . $this->connection->quote((string) $default);
        $constraintsSql = trim($kept . substr($definition, $offset));

        return trim($tokens[0][0] . ' ' . $type . $nullability . $defaultSql . ' ' . $constraintsSql);
    }

    /** @return list<array{string, int}> */
    private function tokens(string $sql): array
    {
        // Keep quoted identifiers, literals, comments and parenthesized expressions intact.
        $pattern = <<<'REGEX'
        ~--[^\r\n]*|/\*.*?\*/|[xX]?'(?:''|[^'])*'|"(?:""|[^"])*"|`(?:``|[^`])*`|\[[^\]]*\]|\d[\d.]*[eE][+-]?\d+|[\w\x80-\xff.$]+|[^\s]~s
        REGEX;

        preg_match_all($pattern, $sql, $matches, PREG_OFFSET_CAPTURE);

        $tokens = [];
        $depth  = 0;
        $start  = 0;

        foreach ($matches[0] as [$token, $position]) {
            if ($token === '(') {
                if ($depth++ === 0) {
                    $start = $position;
                }
            } elseif ($token === ')' && --$depth === 0) {
                $tokens[] = [substr($sql, $start, $position - $start + 1), $start];
            } elseif ($depth === 0 && ! str_starts_with($token, '--') && ! str_starts_with($token, '/*')) {
                $tokens[] = [$token, $position];
            }
        }

        return $tokens;
    }

    private function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function unquoteIdentifier(string $name): string
    {
        return match ($name[0]) {
            '['           => substr($name, 1, -1),
            '"', "'", '`' => str_replace(str_repeat($name[0], 2), $name[0], substr($name, 1, -1)),
            default       => $name,
        };
    }
}
