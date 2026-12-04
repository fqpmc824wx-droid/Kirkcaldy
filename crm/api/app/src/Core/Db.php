<?php
declare(strict_types=1);

namespace KD\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Thin PDO layer. Prepared statements only: every value goes through a bound
 * parameter. Identifiers passed to insert()/update() are validated and
 * back-quoted.
 *
 * IMPORTANT for everyone writing SQL here:
 *  - Always back-quote the tables `lead` and `user`. LEAD is a reserved word in
 *    MySQL 8 (window function); MariaDB accepts it bare, MySQL 8 does not.
 *    tests/test_lint.php fails the build on an unquoted reference.
 *  - Never use NOW(): bind Clock::db() instead (see Clock).
 *  - Emulated prepares are ON so a named parameter may be used twice
 *    (":me ... OR lock_user_id = :me"). Values are still bound, never
 *    concatenated; the DSN pins utf8mb4.
 */
final class Db
{
    private static ?PDO $pdo = null;
    private static int $txDepth = 0;

    /** @param array<string,mixed> $cfg */
    public static function connect(array $cfg): PDO
    {
        $charset = 'utf8mb4';
        if (!empty($cfg['socket'])) {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $cfg['socket'], $cfg['name'], $charset);
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $cfg['host'] ?? 'localhost',
                (int)($cfg['port'] ?? 3306),
                $cfg['name'],
                $charset
            );
        }
        $pdo = new PDO($dsn, (string)$cfg['user'], (string)($cfg['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::MYSQL_ATTR_FOUND_ROWS => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        return $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $cfg = Config::get('db');
            if (!is_array($cfg)) {
                throw new \RuntimeException('Database is not configured');
            }
            self::$pdo = self::connect($cfg);
        }
        return self::$pdo;
    }

    public static function use(?PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::$txDepth = 0;
    }

    /** @param array<string|int,mixed> $params */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $st->bindValue($name, is_bool($v) ? (int)$v : $v, $type);
        }
        $st->execute();
        return $st;
    }

    /** @param array<string|int,mixed> $params @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<string|int,mixed> $params @return list<array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @param array<string|int,mixed> $params */
    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** @param array<string|int,mixed> $params Returns affected rows. */
    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /** @param array<string,mixed> $row Returns the new auto-increment id (0 if none). */
    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::ident($table),
            implode(', ', array_map([self::class, 'ident'], $cols)),
            implode(', ', array_map(static fn($c) => ':' . $c, $cols))
        );
        self::run($sql, $row);
        return (int)self::pdo()->lastInsertId();
    }

    /**
     * @param array<string,mixed> $set
     * @param array<string,mixed> $whereParams named params used by $where (must not clash with $set keys)
     */
    public static function update(string $table, array $set, string $where, array $whereParams = []): int
    {
        $parts = [];
        $params = [];
        foreach ($set as $col => $v) {
            $parts[] = self::ident($col) . ' = :set_' . $col;
            $params['set_' . $col] = $v;
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s', self::ident($table), implode(', ', $parts), $where);
        return self::exec($sql, $params + $whereParams);
    }

    public static function ident(string $name): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('Bad identifier');
        }
        return '`' . $name . '`';
    }

    /**
     * Run $fn inside a transaction. Nested calls join the outer transaction.
     * A deadlock or lock-wait timeout on the outermost call is retried up to 3 times.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function tx(callable $fn): mixed
    {
        if (self::$txDepth > 0) {
            self::$txDepth++;
            try {
                return $fn();
            } finally {
                self::$txDepth--;
            }
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            $pdo = self::pdo();
            $pdo->beginTransaction();
            self::$txDepth = 1;
            try {
                $result = $fn();
                $pdo->commit();
                self::$txDepth = 0;
                return $result;
            } catch (\Throwable $e) {
                self::$txDepth = 0;
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $retryable = $e instanceof PDOException
                    && in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true);
                if ($retryable && $attempt < 3) {
                    usleep(20000 * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    public static function inTx(): bool
    {
        return self::$txDepth > 0;
    }
}
