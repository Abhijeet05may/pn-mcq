<?php
/**
 * Thin PDO wrapper.
 *
 * Every query in the app goes through a prepared statement — there is
 * no string concatenation of user input anywhere. Ordering columns are
 * whitelisted at the call site, never interpolated raw.
 */

declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST, DB_NAME, DB_CHARSET
        );

        try {
            self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
        } catch (PDOException $e) {
            error_log('DB connect failed: ' . $e->getMessage());
            http_response_code(503);
            exit('The database is unavailable right now. Try again shortly.');
        }

        // Timestamps written by MySQL should match the app timezone.
        self::$pdo->exec("SET time_zone = '+05:30'");

        return self::$pdo;
    }

    public static function name(): string
    {
        return DB_NAME;
    }

    /**
     * Run a statement and hand back the PDOStatement.
     *
     * A page that waits a minute or two on an AI provider leaves this
     * connection idle, and a host with a short wait_timeout closes it
     * ("MySQL server has gone away"). Outside a transaction the query is
     * simply run again on a fresh connection. Inside one it is not: the
     * work before it went with the old connection, so the error stands.
     */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        try {
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            if (!self::connectionLost($e) || self::$pdo === null || self::$pdo->inTransaction()) {
                throw $e;
            }
            error_log('Database connection was closed while idle; reconnected. ' . $e->getMessage());
            self::$pdo = null;
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
    }

    /** MySQL 2006 "server has gone away" or 2013 "lost connection". */
    private static function connectionLost(PDOException $e): bool
    {
        $code = (int)($e->errorInfo[1] ?? 0);
        return in_array($code, [2006, 2013], true)
            || str_contains($e->getMessage(), 'server has gone away')
            || str_contains($e->getMessage(), 'Lost connection');
    }

    /** All matching rows. */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** First matching row, or null. */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** First column of the first row. */
    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** INSERT helper. Returns the new id. */
    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql  = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            '`' . implode('`,`', $cols) . '`',
            implode(',', array_fill(0, count($cols), '?'))
        );
        self::run($sql, array_values($data));
        return (int)self::pdo()->lastInsertId();
    }

    /** UPDATE helper. Returns affected row count. */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $set = implode(',', array_map(
            static fn(string $c): string => "`$c` = ?",
            array_keys($data)
        ));
        $sql = "UPDATE `$table` SET $set WHERE $where";
        return self::run($sql, array_merge(array_values($data), $whereParams))->rowCount();
    }

    public static function begin(): void  { self::pdo()->beginTransaction(); }
    public static function commit(): void { self::pdo()->commit(); }
    public static function rollback(): void
    {
        if (self::pdo()->inTransaction()) {
            self::pdo()->rollBack();
        }
    }
}
