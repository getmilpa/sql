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

    private int $transactionDepth = 0;

    private bool $outerTransactionIsImmediate = false;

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
        $stmt = $this->runStatement($sql, $params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->runStatement($sql, $params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        /** @var array<string, mixed>|null $result */
        $result = \is_array($row) ? $row : null;

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchScalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->runStatement($sql, $params);
        $value = $stmt->fetchColumn(0);

        return $value === false ? null : $value;
    }

    /**
     * {@inheritDoc}
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->runStatement($sql, $params);

        return $stmt->rowCount();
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
     * @throws \LogicException for other drivers or when the outer transaction was deferred
     * @throws \PDOException   if SQLite cannot acquire the writer or complete transaction control
     * @throws \Throwable      if the callback fails
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    public function immediateTransaction(callable $callback): mixed
    {
        if ($this->driverName() !== 'sqlite') {
            throw new \LogicException('Immediate transactions require SQLite.');
        }
        if ($this->inTransaction() && !$this->outerTransactionIsImmediate) {
            throw new \LogicException('Cannot promote a deferred transaction. Start the outermost transaction with immediateTransaction().');
        }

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
        $pdo = $this->pdo();
        $level = $this->transactionDepth;
        $savepoint = 'milpa_sp_' . $level;

        if ($level > 0) {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        } elseif ($immediate) {
            // PHP 8.3 PDO SQLite tracks only transactions opened through beginTransaction().
            // Pair a manual BEGIN with SQL transaction control on every supported PHP version.
            $pdo->exec('BEGIN IMMEDIATE');
            $this->outerTransactionIsImmediate = true;
        } else {
            $pdo->beginTransaction();
        }
        ++$this->transactionDepth;

        try {
            $result = $callback($this);

            if ($level > 0) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            } elseif ($immediate) {
                $pdo->exec('COMMIT');
            } elseif ($pdo->inTransaction()) {
                $pdo->commit();
            }

            return $result;
        } catch (\Throwable $error) {
            if ($level > 0) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            } elseif ($immediate) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\PDOException $rollbackError) {
                    // INSERT OR ROLLBACK may have ended the transaction before the callback threw.
                    if (($rollbackError->errorInfo[2] ?? null) !== 'cannot rollback - no transaction is active') {
                        throw $rollbackError;
                    }
                }
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $error;
        } finally {
            $this->transactionDepth = $level;
            if ($level === 0) {
                $this->outerTransactionIsImmediate = false;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0 || ($this->pdo !== null && $this->pdo->inTransaction());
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

        return $this->config !== null ? $this->config->driverPrefix() : '';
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
        $this->transactionDepth = 0;
        $this->outerTransactionIsImmediate = false;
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
            throw new SqlException('SQL statement failed: ' . $error->getMessage(), (int) $error->getCode(), $error);
        }
    }

    /**
     * Opens the lazy PDO handle on demand or fails closed when disabled.
     */
    private function pdo(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if ($this->config === null || !$this->config->enabled) {
            throw new SqlDisabledException('SQL connection is disabled in configuration; no PDO driver was loaded.');
        }

        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ] + $this->config->options;

        try {
            $this->pdo = new \PDO(
                $this->config->dsn,
                $this->config->username,
                $this->config->password,
                $options,
            );
        } catch (\PDOException $error) {
            throw new SqlException('Failed to open PDO connection: ' . $error->getMessage(), (int) $error->getCode(), $error);
        }

        return $this->pdo;
    }
}
