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
 * Deterministic, transactional SQL schema migration runner backed by a validated tracking table.
 *
 * Each migration runs inside its own ACID transaction: if any statement throws, the migration rolls
 * back cleanly and remains unrecorded so subsequent runs can recover predictably.
 */
final readonly class MigrationRunner
{
    private string $table;

    /**
     * @throws MigrationException when `$table` is not a safe SQL identifier
     */
    public function __construct(
        private ConnectionInterface $connection,
        string $table = 'milpa_migrations',
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new MigrationException(\sprintf('Invalid migration tracking table name "%s".', $table));
        }
        $this->table = $table;
    }

    /**
     * Reports which migrations are already applied and which remain pending.
     *
     * @param list<MigrationInterface> $migrations
     */
    public function status(array $migrations): MigrationStatus
    {
        $indexed = $this->indexAndSort($migrations);
        $this->ensureTable();
        $applied = $this->appliedVersions();

        $pending = [];
        foreach (array_keys($indexed) as $version) {
            if (!\in_array($version, $applied, true)) {
                $pending[] = $version;
            }
        }

        return new MigrationStatus(applied: $applied, pending: $pending);
    }

    /**
     * Applies all pending migrations in deterministic version order, each inside an ACID transaction.
     *
     * @param list<MigrationInterface> $migrations
     */
    public function migrate(array $migrations): MigrationReport
    {
        $indexed = $this->indexAndSort($migrations);
        $this->ensureTable();
        $applied = $this->appliedVersions();

        $executed = [];
        $skipped = [];

        foreach ($indexed as $version => $migration) {
            if (\in_array($version, $applied, true)) {
                $skipped[] = $version;

                continue;
            }

            try {
                $this->connection->transaction(function (ConnectionInterface $db) use ($migration, $version): void {
                    $migration->up($db);
                    $db->execute(
                        \sprintf('INSERT INTO %s (version, description, applied_at) VALUES (:version, :description, :applied_at)', $this->table),
                        [
                            'version' => $version,
                            'description' => $migration->description(),
                            'applied_at' => gmdate('Y-m-d\TH:i:s\Z'),
                        ],
                    );
                });
            } catch (\Throwable $error) {
                throw new MigrationException(
                    \sprintf('Migration "%s" failed and was rolled back: %s', $version, $error->getMessage()),
                    0,
                    $error,
                );
            }

            $executed[] = $version;
        }

        return new MigrationReport(executed: $executed, skipped: $skipped);
    }

    /**
     * Rolls back up to `$steps` most recently applied migrations in reverse order inside ACID transactions.
     *
     * @param list<MigrationInterface> $migrations
     */
    public function rollback(array $migrations, int $steps = 1): MigrationReport
    {
        if ($steps < 1) {
            throw new \InvalidArgumentException('Rollback steps must be at least 1.');
        }

        $indexed = $this->indexAndSort($migrations);
        $this->ensureTable();
        $applied = array_reverse($this->appliedVersions());
        $targets = \array_slice($applied, 0, $steps);
        $rolledBack = [];

        foreach ($targets as $version) {
            if (!isset($indexed[$version])) {
                throw new MigrationException(\sprintf('Cannot roll back unknown migration version "%s".', $version));
            }

            $migration = $indexed[$version];

            try {
                $this->connection->transaction(function (ConnectionInterface $db) use ($migration, $version): void {
                    $migration->down($db);
                    $db->execute(
                        \sprintf('DELETE FROM %s WHERE version = :version', $this->table),
                        ['version' => $version],
                    );
                });
            } catch (\Throwable $error) {
                throw new MigrationException(
                    \sprintf('Rollback of migration "%s" failed: %s', $version, $error->getMessage()),
                    0,
                    $error,
                );
            }

            $rolledBack[] = $version;
        }

        return new MigrationReport(rolledBack: $rolledBack);
    }

    /**
     * Validates uniqueness of versions and returns migrations sorted lexicographically by version.
     *
     * @param list<MigrationInterface> $migrations
     *
     * @return array<string, MigrationInterface>
     */
    private function indexAndSort(array $migrations): array
    {
        $indexed = [];
        foreach ($migrations as $migration) {
            $version = trim($migration->version());
            if ($version === '') {
                throw new MigrationException('Migration version cannot be empty.');
            }
            if (isset($indexed[$version])) {
                throw new MigrationException(\sprintf('Duplicate migration version "%s".', $version));
            }
            $indexed[$version] = $migration;
        }
        ksort($indexed, \SORT_STRING);

        return $indexed;
    }

    /**
     * Ensures the migration tracking table exists before reading or writing version records.
     */
    private function ensureTable(): void
    {
        $this->connection->execute(\sprintf(
            'CREATE TABLE IF NOT EXISTS %s (version VARCHAR(191) PRIMARY KEY, description VARCHAR(255) NOT NULL, applied_at VARCHAR(40) NOT NULL)',
            $this->table,
        ));
    }

    /**
     * Reads all applied migration versions ordered ascending by version.
     *
     * @return list<string>
     */
    private function appliedVersions(): array
    {
        $rows = $this->connection->query(\sprintf('SELECT version FROM %s ORDER BY version ASC', $this->table));
        $versions = [];
        foreach ($rows as $row) {
            if (\is_string($row['version'] ?? null)) {
                $versions[] = $row['version'];
            }
        }

        return $versions;
    }
}
