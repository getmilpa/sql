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
 * Versioned, reversible SQL schema migration executed atomically by {@see MigrationRunner}.
 */
interface MigrationInterface
{
    /**
     * Unique, lexicographically sortable version identifier (e.g. `20261215_001_create_accounts`).
     */
    public function version(): string;

    /**
     * Human-readable summary of what this schema migration changes.
     */
    public function description(): string;

    /**
     * Applies the schema change against the active transactional connection.
     */
    public function up(ConnectionInterface $db): void;

    /**
     * Reverts the schema change against the active transactional connection.
     */
    public function down(ConnectionInterface $db): void;
}
