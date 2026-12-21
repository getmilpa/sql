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

use Milpa\Data\EntityInterface;

/**
 * Map a typed document id to a textual SQLite key without losing its type in JSON.
 *
 * @internal
 */
final readonly class StoredDocument
{
    public int|string $id;

    public string $json;

    /**
     * Resolve a fresh identity while the repository owns the writer reservation.
     *
     * @template T of EntityInterface
     *
     * @param TransactionalRepository<T> $repository
     * @param T                          $entity
     */
    public function __construct(TransactionalRepository $repository, EntityInterface $entity)
    {
        $this->id = $entity->id() ?? $repository->nextId();
        $data = $entity->toArray();
        $data['id'] = $this->id;
        $this->json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Require an object with an integer or string id that matches the selected key.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function decode(array $row): array
    {
        if (!\is_string($row['doc'] ?? null)) {
            throw new SqlException('Expected a JSON document.');
        }
        $data = json_decode($row['doc'], true, flags: JSON_THROW_ON_ERROR);
        $id = $data['id'] ?? null;
        if (!\is_array($data) || (!\is_int($id) && !\is_string($id)) || (string) $id !== ($row['id'] ?? null)) {
            throw new SqlException('Document identity is missing, invalid or inconsistent with the stored key.');
        }

        return $data;
    }
}
