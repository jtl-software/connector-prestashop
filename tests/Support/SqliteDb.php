<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A Db that runs the queries against an in-memory SQLite database, so that a test can check what a query selects.
 *
 * Like PrestaShop's Db with MySQL, it returns every value as a string (or null). SHOW COLUMNS, which SQLite does not
 * know, finds no column.
 */
final class SqliteDb extends \Db
{
    private \SQLite3 $sqlite;

    public function __construct(string ...$statements)
    {
        $this->sqlite = new \SQLite3(':memory:');
        $this->sqlite->enableExceptions(true);
        foreach ($statements as $statement) {
            $this->sqlite->exec($statement);
        }
    }

    public function executeS(mixed $sql, bool $array = true, bool $useCache = true): array|bool
    {
        $sql = (string)$sql;
        if (\str_starts_with($sql, 'SHOW COLUMNS')) {
            return [];
        }

        $result = $this->sqlite->query($sql);
        $rows   = [];
        while (($row = $result->fetchArray(\SQLITE3_ASSOC)) !== false) {
            $rows[] = \array_map(static fn(mixed $value): ?string => $value === null ? null : (string)$value, $row);
        }

        return $rows;
    }

    public function getValue(mixed $sql, bool $useCache = true): mixed
    {
        $rows = $this->executeS($sql);

        return \is_array($rows) && $rows !== [] ? \reset($rows[0]) : false;
    }
}
