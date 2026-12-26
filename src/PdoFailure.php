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

/**
 * Keep the original PDO exception for ordinary transaction control failures.
 * Statements and connection attempts supply a prefix and always wrap their cause.
 *
 * @internal
 */
final class PdoFailure
{
    /** Translate only the exceptions covered by the connection's public contract. */
    public static function translate(\PDOException $error, ?string $prefix = null): SqlException|\PDOException
    {
        if (StorageBusyException::matches($error)) {
            return new StorageBusyException($prefix . $error->getMessage(), (int) $error->getCode(), $error);
        }

        return $prefix === null ? $error : new SqlException($prefix . $error->getMessage(), (int) $error->getCode(), $error);
    }
}
