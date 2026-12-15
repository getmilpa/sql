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
 * Immutable execution summary returned by {@see MigrationRunner::migrate()} and {@see MigrationRunner::rollback()}.
 */
final readonly class MigrationReport
{
    /**
     * @param list<string> $executed
     * @param list<string> $skipped
     * @param list<string> $rolledBack
     */
    public function __construct(
        public array $executed = [],
        public array $skipped = [],
        public array $rolledBack = [],
    ) {
    }
}
