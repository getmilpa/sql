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
 * Immutable snapshot of applied and pending migration versions reported by {@see MigrationRunner::status()}.
 */
final readonly class MigrationStatus
{
    /**
     * @param list<string> $applied
     * @param list<string> $pending
     */
    public function __construct(
        public array $applied,
        public array $pending,
    ) {
    }
}
