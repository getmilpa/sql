<?php

/**
 * This file is part of milpa/sql — opt-in transactional SQL and schema migrations for Milpa apps.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/sql
 */

declare(strict_types=1);

namespace Milpa\Sql;

/** A lock prevented a statement or transaction from completing. Retry the whole unit of work. */
final class StorageBusyException extends SqlException
{
    /** Provide a positive delay suitable for a Retry-After header. */
    public function __construct(
        string $message = 'SQL storage is busy.',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly int $retryAfterSeconds = 1,
    ) {
        if ($retryAfterSeconds < 1) {
            throw new \InvalidArgumentException('The retry delay must be at least one second.');
        }

        parent::__construct($message, $code, $previous);
    }

    /** Recognize SQLite writer locks, PostgreSQL lock failures and MySQL lock timeouts or deadlocks. */
    public static function matches(\PDOException $error): bool
    {
        $state = $error->errorInfo[0] ?? $error->getCode();
        $driverCode = $error->errorInfo[1] ?? null;
        if (\in_array($driverCode, [5, 6, 1205, 1213, '5', '6', '1205', '1213'], true)
            || $state === '55P03' || $state === '40P01') {
            return true;
        }

        if ($state !== 'HY000') {
            return false;
        }

        $message = strtolower($error->getMessage() . ' ' . ($error->errorInfo[2] ?? ''));

        return str_contains($message, 'database is locked') || str_contains($message, 'database table is locked');
    }
}
