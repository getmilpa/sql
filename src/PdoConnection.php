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
 * Lazy PDO implementation of {@see ConnectionInterface} with real ACID rollback and nested SAVEPOINT support.
 *
 * Never instantiates {@see \PDO} at construction time: when configured with `enabled: false` (or before the
 * first query executes), zero PDO connections or driver resources are opened.
 */
final class PdoConnection implements ConnectionInterface
{
    private ?\PDO $pdo = null;

    private ?TransactionFrame $transaction = null;

    private function __construct(
        private readonly ?SqlConfig $config,
        ?\PDO $existingPdo = null,
    ) {
        if ($existingPdo !== null) {
            $existingPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $existingPdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
            $this->pdo = $existingPdo;
        }
    }

    /**
     * Creates a lazy connection from a {@see SqlConfig} without opening PDO until first use.
     */
    public static function fromConfig(SqlConfig $config): self
    {
        return new self($config);
    }

    /**
     * Wraps an already-constructed {@see \PDO} handle and enforces exception + associative fetch modes.
     */
    public static function fromPdo(\PDO $pdo): self
    {
        return new self(null, $pdo);
    }

    /**
     * {@inheritDoc}
     */
    public function query(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->runStatement($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->runStatement($sql, $params)->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchScalar(string $sql, array $params = []): mixed
    {
        $value = $this->runStatement($sql, $params)->fetchColumn(0);

        return $value === false ? null : $value;
    }

    /**
     * {@inheritDoc}
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->runStatement($sql, $params)->rowCount();
    }

    /**
     * {@inheritDoc}
     */
    public function lastInsertId(?string $name = null): string
    {
        $id = $this->pdo()->lastInsertId($name);

        return \is_string($id) ? $id : '';
    }

    /**
     * {@inheritDoc}
     */
    public function transaction(callable $callback): mixed
    {
        return $this->runTransaction($callback, false);
    }

    /**
     * Reserves the SQLite writer before the callback runs, so contention is resolved before any reads.
     * Nested calls use savepoints while the outermost transaction holds this reservation.
     *
     * @throws \LogicException      for other drivers or when the outer transaction was deferred
     * @throws StorageBusyException if the database is locked
     * @throws \PDOException        for other transaction control failures
     * @throws \Throwable           if the callback fails
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    public function immediateTransaction(callable $callback): mixed
    {
        return $this->runTransaction($callback, true);
    }

    /**
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    private function runTransaction(callable $callback, bool $immediate): mixed
    {
        $frame = new TransactionFrame($this, $this->transaction, $immediate);
        $pdo = $this->pdo();
        $frame->begin($pdo);
        $this->transaction = $frame;

        try {
            $result = $callback($this);
            $frame->finish($pdo);

            return $result;
        } catch (\Throwable $error) {
            $frame->finish($pdo, $error);

            throw $error;
        } finally {
            $this->transaction = $frame->parent;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function inTransaction(): bool
    {
        return $this->transaction !== null || ($this->pdo !== null && $this->pdo->inTransaction());
    }

    /**
     * {@inheritDoc}
     */
    public function driverName(): string
    {
        if ($this->pdo !== null) {
            $attr = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

            return \is_string($attr) ? strtolower($attr) : '';
        }

        return $this->config?->driverPrefix() ?? '';
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(): void
    {
        $this->pdo = null;
        $this->transaction = null;
    }

    /**
     * Prepares and executes a parameterized statement, wrapping low-level PDO errors in {@see SqlException}.
     *
     * @param array<int|string, mixed> $params
     */
    private function runStatement(string $sql, array $params): \PDOStatement
    {
        try {
            $stmt = $this->pdo()->prepare($sql);
            $stmt->execute($params);

            return $stmt;
        } catch (\PDOException $error) {
            throw PdoFailure::translate($error, 'SQL statement failed: ');
        }
    }

    /**
     * Only an enabled, unopened file database can be known empty without a query.
     * A live handle may still own data even after its path was unlinked.
     */
    public function missingSqliteFile(): bool
    {
        return $this->pdo === null && $this->config?->enabled === true
            && $this->inspectSqlitePath(createParents: false);
    }

    /** Return true for an absent physical file. Reject links before following a path into PDO. */
    private function inspectSqlitePath(bool $createParents): bool
    {
        $path = $this->config?->sqliteFilePath();
        if ($path === null) {
            return false;
        }
        if (str_contains($path, "\0") || str_contains($path, '://')) {
            throw new SqlException('SQLite requires a local file path.');
        }

        clearstatcache(true);
        self::directory(\dirname($path), $createParents);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new SqlException('SQLite database path is not a regular file.');
        }

        return !is_file($path);
    }

    /** Validate each ancestor before creating a child. A concurrent mkdir may win. */
    private static function directory(string $dir, bool $create): void
    {
        $parent = \dirname($dir);
        if ($parent !== $dir) {
            self::directory($parent, $create);
        }
        if ($create && !is_dir($dir) && !@mkdir($dir, 0o775) && !is_dir($dir)) {
            throw new SqlException('Cannot create SQLite parent directory.');
        }
        if (is_link($dir) || (file_exists($dir) && !self::traversable($dir))) {
            throw new SqlException('Unsafe or inaccessible SQLite parent directory.');
        }
    }

    /** On Unix the search bit is required even to distinguish an absent file from a hidden one. */
    private static function traversable(string $dir): bool
    {
        return is_dir($dir) && (\DIRECTORY_SEPARATOR !== '/' || is_executable($dir));
    }

    /**
     * Opens the lazy PDO handle on demand or fails closed when disabled.
     */
    private function pdo(): \PDO
    {
        $this->transaction?->assertActive();
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if ($this->config === null || !$this->config->enabled) {
            throw new SqlDisabledException('SQL connection is disabled in configuration; no PDO driver was loaded.');
        }

        $this->inspectSqlitePath(createParents: true);
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ] + $this->config->options;

        try {
            $pdo = new \PDO(
                $this->config->dsn,
                $this->config->username,
                $this->config->password,
                $options,
            );
            if ($this->config->busyTimeoutMs !== null && $this->config->driverPrefix() === 'sqlite') {
                $pdo->exec('PRAGMA busy_timeout = ' . $this->config->busyTimeoutMs);
            }
            $this->pdo = $pdo;
        } catch (\PDOException $error) {
            throw PdoFailure::translate($error, 'Failed to open PDO connection: ');
        }

        return $this->pdo;
    }
}
