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

/** Supplies the application's versioned migrations to database operations. */
interface MigrationProviderInterface
{
    /**
     * Provide the migrations that the runner should order and validate.
     *
     * @return list<MigrationInterface>
     */
    public function migrations(): array;
}
