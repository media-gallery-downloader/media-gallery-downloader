<?php

namespace App\Services\Maintenance;

use RuntimeException;

/**
 * Reads the rows of chosen tables from a text SQL dump: mysqldump's
 * (backtick-quoted names, backslash escapes, many rows per INSERT, no column
 * lists) or a standard one such as sqlite3's .dump (double-quoted names,
 * doubled quotes, one INSERT per row).
 *
 * A row's values are named from its INSERT's column list, else from the
 * table's CREATE TABLE; a row neither names is refused, never read by
 * position. Only plain values are read (strings, numbers, NULL); a row that
 * holds an expression is refused too.
 */
final class SqlDump
{
    private const WORD = 'word';

    private const QUOTED = 'quoted';

    private const NUMBER = 'number';

    private const SYMBOL = 'symbol';

    /** Definitions in a CREATE TABLE that are not columns. */
    private const NOT_COLUMNS = ['PRIMARY', 'KEY', 'UNIQUE', 'INDEX', 'CONSTRAINT', 'FOREIGN', 'CHECK', 'FULLTEXT', 'SPATIAL'];

    private const BACKSLASH_ESCAPES = [
        '0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1A",
        // MySQL keeps the backslash of these two (they matter only in LIKE).
        '%' => '\%', '_' => '\_',
    ];

    private int $at = 0;

    /** MySQL escapes with backslashes; standard SQL keeps a backslash as it is. */
    private readonly bool $backslashEscapes;

    private function __construct(private readonly string $sql)
    {
        $this->backslashEscapes = (bool) preg_match(
            '/^-- (?:MySQL|MariaDB) dump|\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`|\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`/mi',
            $sql,
        );
    }

    /**
     * The tables of $tables the dump has (a CREATE TABLE or an INSERT), each
     * with its column names and its rows keyed by them.
     *
     * @param  list<string>  $tables
     * @return array<string, array{columns: list<string>, rows: list<array<string, int|float|string|null>>}>
     *
     * @throws RuntimeException when a row can't be read or named
     */
    public static function read(string $sql, array $tables): array
    {
        $dump = new self($sql);
        $wanted = array_map('strtolower', $tables);
        $created = [];
        $inserts = [];

        while (($token = $dump->token()) !== null) {
            $verb = $token[0] === self::WORD ? strtoupper($token[1]) : '';

            if ($verb === 'CREATE' && ($table = $dump->createdTable($wanted)) !== null) {
                $created[$table] = $dump->columnDefinitions();
            } elseif (($verb === 'INSERT' || $verb === 'REPLACE') && ($table = $dump->insertTable($wanted)) !== null) {
                $inserts[$table][] = $dump->insertRows($table);
            }

            if ($token !== [self::SYMBOL, ';']) {
                $dump->skipStatement();
            }
        }

        $read = [];
        foreach ($wanted as $table) {
            if (isset($created[$table]) || isset($inserts[$table])) {
                $read[$table] = self::named($table, $created[$table] ?? null, $inserts[$table] ?? []);
            }
        }

        return $read;
    }

    /**
     * @param  list<string>|null  $created  the CREATE TABLE's columns
     * @param  list<array{columns: list<string>|null, rows: list<list<int|float|string|null>>}>  $inserts
     * @return array{columns: list<string>, rows: list<array<string, int|float|string|null>>}
     */
    private static function named(string $table, ?array $created, array $inserts): array
    {
        $columns = $created ?? [];
        $rows = [];

        foreach ($inserts as $insert) {
            $names = $insert['columns'] ?? $created
                ?? throw new RuntimeException("The dump's {$table} rows don't name their columns, and it has no CREATE TABLE for {$table} to name them from.");
            $columns = array_values(array_unique([...$columns, ...$names]));

            foreach ($insert['rows'] as $values) {
                if (count($values) !== count($names)) {
                    throw new RuntimeException(sprintf('A %s row in the dump has %d values for %d columns.', $table, count($values), count($names)));
                }

                $rows[] = array_combine($names, $values);
            }
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * After CREATE: the table's name, when it is one of $wanted.
     *
     * @param  list<string>  $wanted
     */
    private function createdTable(array $wanted): ?string
    {
        $token = $this->token();
        if ($token !== null && $token[0] === self::WORD && strtoupper($token[1]) === 'TEMPORARY') {
            $token = $this->token();
        }

        if ($token === null || $token[0] !== self::WORD || strtoupper($token[1]) !== 'TABLE') {
            return null;
        }

        $this->skipWords(['IF', 'NOT', 'EXISTS']);
        $table = $this->tableName();

        return $table !== null && in_array($table, $wanted, true) && $this->next([self::SYMBOL, '(']) ? $table : null;
    }

    /**
     * After INSERT or REPLACE: the table's name, when it is one of $wanted.
     *
     * @param  list<string>  $wanted
     */
    private function insertTable(array $wanted): ?string
    {
        $this->skipWords(['LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'IGNORE', 'OR', 'REPLACE', 'ABORT', 'FAIL', 'ROLLBACK']);

        if (! $this->nextWord('INTO')) {
            return null;
        }

        $table = $this->tableName();

        return $table !== null && in_array($table, $wanted, true) ? $table : null;
    }

    /**
     * The column names in a CREATE TABLE's definitions, after its "(".
     *
     * @return list<string>
     */
    private function columnDefinitions(): array
    {
        $columns = [];

        while (($token = $this->token()) !== null && $token !== [self::SYMBOL, ')']) {
            $isColumn = $token[0] === self::QUOTED
                || ($token[0] === self::WORD && ! in_array(strtoupper($token[1]), self::NOT_COLUMNS, true));

            if ($isColumn) {
                $columns[] = (string) $token[1];
            }

            // The rest of the definition, to the "," or ")" that ends it.
            $depth = 0;
            while (($token = $this->token()) !== null) {
                if ($token === [self::SYMBOL, '(']) {
                    $depth++;
                } elseif ($token === [self::SYMBOL, ')'] && $depth-- === 0) {
                    return $columns;
                } elseif ($token === [self::SYMBOL, ','] && $depth === 0) {
                    break;
                }
            }
        }

        return $columns;
    }

    /**
     * An INSERT's column list, if it has one, and its rows of values.
     *
     * @return array{columns: list<string>|null, rows: list<list<int|float|string|null>>}
     */
    private function insertRows(string $table): array
    {
        $columns = null;

        if ($this->next([self::SYMBOL, '('])) {
            $columns = [];
            while (($token = $this->token()) !== null && $token !== [self::SYMBOL, ')']) {
                if ($token[0] === self::WORD || $token[0] === self::QUOTED) {
                    $columns[] = (string) $token[1];
                }
            }
        }

        $rows = [];
        // INSERT ... SELECT, or anything else without values, adds no rows.
        if (! $this->nextWord('VALUES') && ! $this->nextWord('VALUE')) {
            return ['columns' => $columns, 'rows' => $rows];
        }

        while ($this->next([self::SYMBOL, '('])) {
            $rows[] = $this->rowValues($table);

            if (! $this->next([self::SYMBOL, ','])) {
                break;
            }
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * One row's values, after its "(".
     *
     * @return list<int|float|string|null>
     */
    private function rowValues(string $table): array
    {
        $values = [];

        while (true) {
            $token = $this->token() ?? throw new RuntimeException("The dump ends inside a {$table} row.");

            // A character set before a string, as in _utf8mb4'text'.
            if ($token[0] === self::WORD && str_starts_with($token[1], '_')) {
                $token = $this->token() ?? $token;
            }

            $values[] = match (true) {
                $token[0] === self::QUOTED && $token[2] !== '`' => $token[1],
                $token[0] === self::NUMBER => $token[1],
                $token[0] === self::WORD && strtoupper($token[1]) === 'NULL' => null,
                $token[0] === self::WORD && strtoupper($token[1]) === 'TRUE' => 1,
                $token[0] === self::WORD && strtoupper($token[1]) === 'FALSE' => 0,
                default => throw new RuntimeException("A {$table} row in the dump holds an expression, not a plain value, near \"{$token[1]}\"."),
            };

            $after = $this->token();
            if ($after === [self::SYMBOL, ')']) {
                return $values;
            }

            if ($after !== [self::SYMBOL, ',']) {
                throw new RuntimeException("A {$table} row in the dump holds an expression, not a plain value, near \"{$token[1]}\".");
            }
        }
    }

    /**
     * A table name, lowercased, without its schema ("db"."table" is table).
     */
    private function tableName(): ?string
    {
        $token = $this->token();
        if ($token === null || ($token[0] !== self::WORD && $token[0] !== self::QUOTED)) {
            return null;
        }

        $name = (string) $token[1];
        $at = $this->at;

        if ($this->next([self::SYMBOL, '.'])) {
            $table = $this->token();

            if ($table !== null && ($table[0] === self::WORD || $table[0] === self::QUOTED)) {
                return strtolower((string) $table[1]);
            }
        }

        $this->at = $at;

        return strtolower($name);
    }

    /**
     * Move past the rest of the statement, to just after its ";".
     */
    private function skipStatement(): void
    {
        while (($token = $this->token()) !== null && $token !== [self::SYMBOL, ';']) {
            // Nothing to keep.
        }
    }

    /**
     * Move past any of $words that come next.
     *
     * @param  list<string>  $words
     */
    private function skipWords(array $words): void
    {
        while (true) {
            $at = $this->at;
            $token = $this->token();

            if ($token === null || $token[0] !== self::WORD || ! in_array(strtoupper($token[1]), $words, true)) {
                $this->at = $at;

                return;
            }
        }
    }

    private function nextWord(string $word): bool
    {
        $at = $this->at;
        $token = $this->token();

        if ($token !== null && $token[0] === self::WORD && strtoupper($token[1]) === $word) {
            return true;
        }

        $this->at = $at;

        return false;
    }

    /**
     * Move past $expected if it comes next.
     *
     * @param  array{string, string}  $expected
     */
    private function next(array $expected): bool
    {
        $at = $this->at;

        if ($this->token() === $expected) {
            return true;
        }

        $this->at = $at;

        return false;
    }

    /**
     * The next token, past any space and comments: [kind, value], and for a
     * quoted one its quote character too. Each call reads on from where the
     * last one stopped.
     *
     * @return array{0: string, 1: int|float|string, 2?: string}|null
     *
     * @phpstan-impure
     */
    private function token(): ?array
    {
        if (preg_match('/(?:\s++|--[^\n]*+|#[^\n]*+|\/\*.*?\*\/)++/As', $this->sql, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
        }

        if ($this->at >= strlen($this->sql)) {
            return null;
        }

        $char = $this->sql[$this->at];

        if ($char === "'" || $char === '"' || $char === '`') {
            return [self::QUOTED, $this->quoted($char), $char];
        }

        if (preg_match('/-?\d++(?:\.\d++)?(?:[eE][+-]?\d++)?/A', $this->sql, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);
            // Digits only, and no larger than PHP's integers.
            $isInteger = (string) (int) $match[0] === $match[0];

            return [self::NUMBER, $isInteger ? (int) $match[0] : (float) $match[0]];
        }

        if (preg_match('/[A-Za-z_][A-Za-z0-9_$]*+/A', $this->sql, $match, 0, $this->at)) {
            $this->at += strlen($match[0]);

            return [self::WORD, $match[0]];
        }

        $this->at++;

        return [self::SYMBOL, $char];
    }

    /**
     * The quoted text starting here, unescaped.
     */
    private function quoted(string $quote): string
    {
        $escapes = $this->backslashEscapes && $quote !== '`';
        $pattern = $escapes
            ? "/{$quote}((?:[^{$quote}\\\\]++|\\\\.|{$quote}{$quote})*+){$quote}/As"
            : "/{$quote}((?:[^{$quote}]++|{$quote}{$quote})*+){$quote}/As";

        if (! preg_match($pattern, $this->sql, $match, 0, $this->at)) {
            throw new RuntimeException('The dump ends inside a quoted value.');
        }

        $this->at += strlen($match[0]);

        if (! $escapes) {
            return str_replace($quote.$quote, $quote, $match[1]);
        }

        return (string) preg_replace_callback(
            "/\\\\(.)|{$quote}{$quote}/s",
            fn (array $m) => isset($m[1]) ? (self::BACKSLASH_ESCAPES[$m[1]] ?? $m[1]) : $quote,
            $match[1],
        );
    }
}
