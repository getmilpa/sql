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

/** A JSON value and whether it came from a previously committed receipt. */
final readonly class IdempotentResult
{
    /** JSON objects are represented by associative arrays on both execution and replay. */
    public function __construct(public mixed $value, public bool $replayed)
    {
    }
}
