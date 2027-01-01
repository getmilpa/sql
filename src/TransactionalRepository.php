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
use Milpa\Data\PagesResults;
use Milpa\Data\RepositoryInterface;

/**
 * A SQLite document repository on the caller's connection. Share that connection
 * and start immediateTransaction() before reading anything that informs a write.
 *
 * @template T of EntityInterface
 *
 * @implements RepositoryInterface<T>
 * @implements PagesResults<T>
 */
final readonly class TransactionalRepository implements RepositoryInterface, PagesResults
{
    private string $table;

    /**
     * Bind one entity type without opening PDO. The default table matches milpa/data.
     *
     * @param class-string<T> $entityClass
     */
    public function __construct(
        private PdoConnection $db,
        private string $entityClass,
        ?string $table = null,
    ) {
        if ($db->driverName() !== 'sqlite') {
            throw new \InvalidArgumentException('TransactionalRepository requires SQLite.');
        }
        if (!class_exists($entityClass) || !is_subclass_of($entityClass, EntityInterface::class) || (new \ReflectionClass($entityClass))->isAbstract()) {
            throw new \InvalidArgumentException('Expected a concrete entity class.');
        }

        $table ??= self::defaultTable($entityClass);
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $table) !== 1 || str_starts_with(strtolower($table), 'sqlite_')) {
            throw new \InvalidArgumentException('Expected a valid, non-reserved SQLite table name.');
        }
        $this->table = '"' . $table . '"';
    }

    /** {@inheritDoc} */
    public function find(int|string $id): ?EntityInterface
    {
        $row = $this->db->fetchOne("SELECT id AS id, doc AS doc FROM {$this->table()} WHERE id = :id", ['id' => (string) $id]);

        return $row === null ? null : $this->hydrate(StoredDocument::decode($row));
    }

    /** {@inheritDoc} */
    public function save(EntityInterface $entity): int|string
    {
        if ($entity::class !== $this->entityClass) {
            throw new \InvalidArgumentException('The entity does not belong to this repository.');
        }

        return $this->db->immediateTransaction(function () use ($entity): int|string {
            $document = new StoredDocument($this, $entity);
            $this->db->execute(
                "INSERT INTO {$this->table()} (id, doc) VALUES (:id, :doc) ON CONFLICT(id) DO UPDATE SET doc = excluded.doc",
                ['id' => (string) $document->id, 'doc' => $document->json],
            );

            return $document->id;
        });
    }

    /** {@inheritDoc} */
    public function delete(int|string $id): void
    {
        $this->db->immediateTransaction(function () use ($id): void {
            $this->db->execute("DELETE FROM {$this->table()} WHERE id = :id", ['id' => (string) $id]);
        });
    }

    /** {@inheritDoc} */
    public function all(): array
    {
        return $this->query([]);
    }

    /** Only canonical integer strings count. In particular, '01' and '1' are distinct keys. */
    public function nextId(): int
    {
        $max = $this->db->fetchScalar(
            "SELECT MAX(CAST(id AS INTEGER)) FROM {$this->table()} WHERE CAST(CAST(id AS INTEGER) AS TEXT) = id",
        );
        if ((int) $max === PHP_INT_MAX) {
            throw new \OverflowException('No larger integer id is available.');
        }

        return (int) $max + 1;
    }

    /** {@inheritDoc} */
    public function query(array $criteria): array
    {
        return $this->select($criteria);
    }

    /** {@inheritDoc} */
    public function page(array $criteria, int $limit, int $offset = 0): array
    {
        if ($limit < 0 || $offset < 0) {
            throw new \InvalidArgumentException('Page bounds must be non-negative.');
        }

        return $this->select($criteria, $limit, $offset);
    }

    /**
     * Limit unfiltered reads in SQLite. A strict PHP filter must precede slicing.
     *
     * @param array<string, mixed> $criteria
     *
     * @return list<T>
     */
    private function select(array $criteria, ?int $limit = null, int $offset = 0): array
    {
        $sql = "SELECT id AS id, doc AS doc FROM {$this->table()} ORDER BY seq";
        $bounded = $criteria === [] && $limit !== null;
        $rows = $bounded
            ? $this->db->query($sql . ' LIMIT :size OFFSET :start', ['size' => $limit, 'start' => $offset])
            : $this->db->query($sql);

        $matches = [];
        foreach ($rows as $row) {
            $data = StoredDocument::decode($row);
            if (self::matches($data, $criteria)) {
                $matches[] = $data;
            }
        }

        if (!$bounded && $limit !== null) {
            $matches = \array_slice($matches, $offset, $limit);
        }

        return array_map($this->hydrate(...), $matches);
    }

    /**
     * Distinguish a missing field from a stored null and numeric strings from numbers.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $criteria
     */
    private static function matches(array $data, array $criteria): bool
    {
        foreach ($criteria as $field => $expected) {
            if (!array_key_exists($field, $data) || $data[$field] !== $expected) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reject an entity that silently discards or coerces its stored identity.
     *
     * @param array<string, mixed> $data
     *
     * @return T
     */
    private function hydrate(array $data): EntityInterface
    {
        $entity = $this->entityClass::fromArray($data);
        if ($entity->id() !== $data['id']) {
            throw new SqlException('Hydration changed the stored entity id.');
        }

        return $entity;
    }

    /** A rolled-back creation or a reconnect can invalidate a cached schema flag. */
    private function table(): string
    {
        $this->db->execute(
            "CREATE TABLE IF NOT EXISTS {$this->table} (seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, doc TEXT NOT NULL)",
        );

        // SQLite matches identifiers without regard to ASCII case, but PRAGMA and unaliased reads preserve the declared spelling.
        $columns = array_column($this->db->query("PRAGMA table_info({$this->table})"), 'name');
        if (array_diff(['seq', 'id', 'doc'], array_map('strtolower', $columns)) !== []) {
            throw new SqlException(sprintf(
                'Table %s has columns (%s). TransactionalRepository is a JSON document store requiring (seq, id, doc), '
                . 'not an ORM for relational tables created by migrations. Omit the third argument to TransactionalRepository '
                . 'or use a dedicated document table. Query the relational table directly via ConnectionInterface or PdoConnection.',
                $this->table,
                implode(', ', $columns),
            ));
        }

        return $this->table;
    }

    /**
     * Match the published table convention, including namespace disambiguation.
     *
     * @param class-string<T> $class
     */
    private static function defaultTable(string $class): string
    {
        $short = (new \ReflectionClass($class))->getShortName();
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $short);

        return strtolower((string) $snake) . '_' . hash('crc32b', $class);
    }
}
