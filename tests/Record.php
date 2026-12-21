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

namespace Milpa\Sql\Tests;

use Milpa\Data\EntityInterface;

/** A minimal document that preserves the types of all stored fields. */
readonly class Record implements EntityInterface
{
    /** @param array<string, mixed> $fields */
    final public function __construct(private int|string|null $key = null, private array $fields = [])
    {
    }

    public function id(): int|string|null
    {
        return $this->key;
    }

    public function toArray(): array
    {
        return ['id' => $this->key] + $this->fields;
    }

    public static function fromArray(array $row): static
    {
        $key = $row['id'] ?? null;
        if (!\is_int($key) && !\is_string($key)) {
            throw new \DomainException('Expected an id.');
        }

        return new static($key, $row);
    }
}
