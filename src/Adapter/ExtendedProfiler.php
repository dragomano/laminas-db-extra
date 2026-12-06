<?php

declare(strict_types=1);

namespace Laminas\Db\Extra\Adapter;

use Laminas\Db\Adapter\Platform\Mysql;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Platform\Postgresql;
use Laminas\Db\Adapter\Profiler\Profiler;
use Laminas\Db\Adapter\StatementContainerInterface;
use Laminas\Db\Sql\Exception\InvalidArgumentException;

/**
 * @phpstan-type BacktraceFrame array{
 *     file?: string,
 *     line?: int,
 *     function?: string,
 *     class?: string,
 * }
 */
class ExtendedProfiler extends Profiler
{
    private const MAX_SELECT_LENGTH_FOR_FORMATTING = 100;

    public function __construct(protected ?PlatformInterface $platform = null) {}

    public function profilerStart($target): self
    {
        $profileInformation = [
            'sql'        => '',
            'parameters' => null,
            'start'      => microtime(true),
            'end'        => null,
            'elapse'     => null,
            'backtrace'  => $this->captureBacktrace(),
        ];

        if ($target instanceof StatementContainerInterface) {
            if ($this->platform !== null) {
                $profileInformation['sql'] = $this->getRealSqlFromStatement($target);
            } else {
                $profileInformation['sql'] = $target->getSql() ?? '';
            }

            $parameters = $target->getParameterContainer();

            $profileInformation['parameters'] = $parameters === null ? null : clone $parameters;
        } elseif (is_string($target)) {
            $profileInformation['sql'] = $target;
        } else {
            throw new InvalidArgumentException(
                __FUNCTION__ . ' takes either a StatementContainer or a string'
            );
        }

        $this->profiles[$this->currentIndex] = $profileInformation;

        return $this;
    }

    /**
     * @return array{
     *     file: string,
     *     line: int,
     *     function: string,
     *     full_trace: list<BacktraceFrame>,
     * }|null
     */
    protected function captureBacktrace(): ?array
    {
        $backtrace     = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20);
        $relevantFrame = null;

        foreach ($backtrace as $frame) {
            if (! $this->isFrameIgnored($frame) && $this->isFrameRelevant($frame)) {
                $relevantFrame = $frame;

                break;
            }
        }

        if ($relevantFrame) {
            return [
                'file'       => $relevantFrame['file'] ?? 'unknown',
                'line'       => $relevantFrame['line'] ?? 0,
                'function'   => $relevantFrame['function'],
                'full_trace' => array_slice($backtrace, 0, 5),
            ];
        }

        return null;
    }

    /** @param BacktraceFrame $frame */
    protected function isFrameIgnored(array $frame): bool
    {
        $file        = str_replace('\\', '/', $frame['file'] ?? '');
        $function    = $frame['function'] ?? '';
        $class       = ltrim($frame['class'] ?? '', '\\');
        $fromPackage = str_starts_with($class, 'Laminas\\Db\\Extra\\');

        return stripos($function, 'profiler') !== false
            || str_ends_with(strtolower($file), 'profiler.php')
            || $function === 'captureBacktrace'
            || str_starts_with($file, 'phar://')
            || preg_match('~^(?:[a-z]:)?/(?:usr|windows)/~i', $file) === 1
            || (! $fromPackage && (str_starts_with($class, 'Laminas\\') || str_contains('/' . strtolower($file), '/vendor/')));
    }

    /** @param BacktraceFrame $frame */
    protected function isFrameRelevant(array $frame): bool
    {
        return isset($frame['file'])
            && $frame['file'] !== ''
            && isset($frame['class'])
            && $frame['class'] !== '';
    }

    protected function getRealSqlFromStatement(StatementContainerInterface $statement): string
    {
        $parameters = $statement->getParameterContainer()?->getNamedArray() ?? [];

        return $this->renderSql($statement->getSql() ?? '', 0, $parameters);
    }

    protected function formatSql(string $sql, int $indentLevel = 0): string
    {
        return $this->renderSql($sql, $indentLevel, []);
    }

    /** @param array<array-key, mixed> $parameters */
    private function renderSql(string $sql, int $indentLevel, array $parameters): string
    {
        $opaque     = [];
        $position   = 0;
        $platform   = $this->platform;
        $positional = array_filter($parameters, is_int(...), ARRAY_FILTER_USE_KEY);
        $positional = $positional === [] ? array_values($parameters) : $positional;

        $code = preg_replace_callback(
            $this->sqlTokenPattern(),
            static function (array $match) use ($parameters, $positional, $platform, &$position, &$opaque): string {
                $token = $match[0];

                if (isset($match['placeholder'])) {
                    $bindings = $parameters;
                    $key      = substr($token, 1);

                    if ($token === '?') {
                        $bindings = $positional;
                        $key      = $position++;
                    } elseif (array_key_exists($token, $bindings)) {
                        $key = $token;
                    }

                    if ($platform === null || ! array_key_exists($key, $bindings)) {
                        return $token;
                    }

                    $value = $bindings[$key];
                    $token = $value === null ? 'NULL' : $platform->quoteTrustedValue($value);
                }

                // Restore quoted values only after formatting, without scanning their contents again.
                $marker          = "\x01" . count($opaque) . "\x01";
                $opaque[$marker] = $token;

                return $marker;
            },
            $sql
        );

        return $code === null ? $sql : strtr($this->formatCode($code, $indentLevel, $opaque), $opaque);
    }

    private function sqlTokenPattern(): string
    {
        $mysql       = $this->platform instanceof Mysql;
        $postgres    = $this->platform instanceof Postgresql;
        $lineComment = $mysql ? '(?:--(?=[\x00-\x20]|\z)|#)' : '--';

        $opaque = [
            '[\x01\x02]',
            $lineComment . '[^\r\n]*(?:\r\n|\r|\n|\z)',
            '(?<comment>/\*(?:(?&comment)|[^*/]++|/(?!\*)|\*(?!/))*+(?:\*/|\z))',
            '\x60(?:\x60\x60|[^\x60])*+(?:\x60|\z)',
            '\?\?|\?\||\?&|@\?',
        ];

        if ($mysql || $this->platform === null) {
            $opaque[] = <<<'REGEX'
            '(?:''|\\(?:.|\z)|[^'\\])*+(?:'|\z)|"(?:""|\\(?:.|\z)|[^"\\])*+(?:"|\z)
            REGEX;
        } else {
            if ($postgres) {
                $opaque[] = <<<'REGEX'
                (?<![\w$])[Ee]'(?:''|\\(?:.|\z)|[^'\\])*+(?:'|\z)
                REGEX;
            }

            $opaque[] = <<<'REGEX'
            '(?:''|[^'])*+(?:'|\z)|"(?:""|[^"])*+(?:"|\z)
            REGEX;
        }

        if ($postgres || $this->platform === null) {
            $opaque[] = '(?<![\w$\x80-\xff])(?<dollar>\$(?:[a-zA-Z_\x80-\xff][\w\x80-\xff]*)?\$).*?(?:\k<dollar>|\z)';
        }

        if (! $mysql && ! $postgres) {
            $opaque[] = '\[(?:\]\]|[^\]])*+(?:\]|\z)';
        }

        return '~(?:' . implode('|', $opaque) . ')|(?<placeholder>(?<!:):[a-zA-Z_0-9]++|\?(?![0-9]))~s';
    }

    /** @param array<string, string> $opaque */
    private function formatCode(string $sql, int $indentLevel, array $opaque): string
    {
        $sql = $this->normalizeWhitespace(trim($sql));
        $sql = preg_replace('/\bIN\s*(?=\()/i', 'IN ', $sql) ?? $sql;

        $subqueries = [];

        $sql = $this->maskSubqueries($sql, $indentLevel, $opaque, $subqueries);

        $pattern = '/[()]| (FROM|WHERE|ORDER BY|GROUP BY|HAVING|LIMIT|OFFSET|(?:LEFT|RIGHT|FULL)(?: OUTER)? JOIN|(?:INNER|OUTER|CROSS) JOIN|JOIN|AND|OR)(?= )/i';
        preg_match_all($pattern, $sql, $matches, PREG_OFFSET_CAPTURE);

        $depth     = 0;
        $start     = 0;
        $formatted = '';
        $indent    = str_repeat('    ', $indentLevel);

        foreach ($matches[0] as [$token, $offset]) {
            if ($token === '(' || $token === ')') {
                $depth += $token === '(' ? 1 : -1;

                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            $keyword  = strtoupper(trim($token));
            $fragment = substr($sql, $start, $offset - $start);

            if ($start === 0 && $keyword === 'FROM') {
                $fragment = $this->formatSelectList($fragment, $indent . '    ', $opaque, $subqueries);
            }

            $formatted .= $fragment . "\n" . $indent;
            if ($keyword === 'AND' || $keyword === 'OR') {
                $formatted .= '    ';
            }

            $formatted .= $keyword;
            $start      = $offset + strlen($token);
        }

        return strtr($formatted . substr($sql, $start), $subqueries);
    }

    private function normalizeWhitespace(string $sql): string
    {
        return preg_replace_callback('/\s+/', static function (array $match) use ($sql): string {
            [$space, $offset] = $match[0];

            // PostgreSQL concatenates literals separated by whitespace containing a newline.
            if (($sql[$offset - 1] ?? '') === "\x01"
                && ($sql[$offset + strlen($space)] ?? '') === "\x01"
                && strpbrk($space, "\r\n") !== false
            ) {
                return $space;
            }

            return ' ';
        }, $sql, flags: PREG_OFFSET_CAPTURE) ?? $sql;
    }

    /**
     * @param array<string, string> $opaque
     * @param array<string, string> $subqueries
     */
    private function formatSelectList(string $sql, string $indent, array $opaque, array $subqueries): string
    {
        if (! preg_match('/^(SELECT) (.+)$/is', $sql, $match)) {
            return $sql;
        }

        $columns = $this->splitColumnsSmart($match[2]);
        $list    = strtr(strtr($match[2], $subqueries), $opaque);

        if (count($columns) <= 2 && strlen($list) < self::MAX_SELECT_LENGTH_FOR_FORMATTING) {
            return $sql;
        }

        return $match[1] . "\n" . $indent . implode(",\n" . $indent, $columns);
    }

    /** @return list<string> */
    protected function splitColumnsSmart(string $selectPart): array
    {
        $columns = [];
        $depth   = 0;
        $start   = 0;

        preg_match_all('/[(),]/', $selectPart, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$token, $offset]) {
            if ($token === ',' && $depth === 0) {
                $columns[] = trim(substr($selectPart, $start, $offset - $start));
                $start     = $offset + 1;
            } elseif ($token !== ',') {
                $depth += $token === '(' ? 1 : -1;
            }
        }

        $columns[] = trim(substr($selectPart, $start));

        return $columns;
    }

    /**
     * @param array<string, string> $opaque
     * @param array<string, string> $subqueries
     */
    private function maskSubqueries(string $sql, int $indentLevel, array $opaque, array &$subqueries): string
    {
        $offset = 0;
        while (preg_match('/\(\s*(?:SELECT|WITH)\b/i', $sql, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $open  = $match[0][1];
            $close = $this->findClosingBracket($sql, $open);

            if ($close === -1) {
                break;
            }

            $subquery            = substr($sql, $open + 1, $close - $open - 2);
            $indent              = str_repeat('    ', $indentLevel + 1);
            $formatted           = $this->formatCode($subquery, $indentLevel + 2, $opaque);
            $marker              = "\x02" . count($subqueries) . "\x02";
            $subqueries[$marker] = "(\n" . $indent . '    ' . $formatted . "\n" . $indent . ')';
            $sql                 = substr_replace($sql, $marker, $open, $close - $open);
            $offset              = $open + strlen($marker);
        }

        return $sql;
    }

    protected function findClosingBracket(string $sql, int $openPos): int
    {
        $depth  = 1;
        $offset = $openPos + 1;

        while (($offset += strcspn($sql, '()', $offset)) < strlen($sql)) {
            $depth += $sql[$offset++] === '(' ? 1 : -1;
            if ($depth === 0) {
                return $offset;
            }
        }

        return -1;
    }
}
